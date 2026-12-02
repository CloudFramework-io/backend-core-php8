<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   Process: /cloud-platform/threat-management
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 5409951032016896, 5125911624286208
/**
 * QUEUE calls end-points
 * This feature allows in a very easy way to queue calls to end-points adding /queue at the beginning of the url
 * It uses GCP Task Manager as engine to queue your calls.
 *
 * Since 8.5.32:
 *  - Only the servers of the application can enqueue: the call has to send the header X-CF-QUEUE-KEY with the key of
 *    the env var CF_QUEUE_KEY (or the config-var core.queue.key). Without a configured key every call is rejected.
 *    CoreRequest adds the header by itself to the calls to /queue/ of the hosts of the application
 *    (CoreRequest::isQueueKeyTarget()).
 *  - The interactive mode (_interactive) has been removed and _extra_headers is ignored.
 *  - The task forwards only application X-* headers: never X-AppEngine-*, X-Google-*, X-Forwarded-*, X-Cloud-*,
 *    X-CloudTasks-* nor X-CF-QUEUE-KEY.
 *  - The queue is the config-var core.queue.queue_id or, without it, the env var QUEUE_ID. Project and region come only
 *    from the env vars PROJECT_ID and LOCATION_ID (since 8.5.30 _project_id, _location_id and _queue_id are ignored).
 *  - When Cloud Tasks does not create the task the answer is 503 queue-task-not-created.
 *  - The task runs once: see RESTful::queuedTaskAlreadyExecuted().
 *
 * More info:
 *  - https://cloud.google.com/tasks/docs/creating-appengine-tasks
 *  - https://github.com/GoogleCloudPlatform/php-docs-samples/blob/master/appengine/php72/tasks/snippets/src/create_task.php
 *  - https://console.developers.google.com/apis/api/cloudtasks.googleapis.com/overview?project={{PROJECT-ID}}
 *
 * Headers sent by a task:
 *  - X-CloudTasks-QueueName	The name of the queue.
 *  - X-CloudTasks-TaskName	The "short" name of the task, or, if no name was specified at creation, a unique system-generated id. This is the my-task-id value in the complete task name, ie, task_name = projects/my-project-id/locations/my-location/queues/my-queue-id/tasks/my-task-id.
 *  - X-CloudTasks-TaskRetryCount	The number of times this task has been retried. For the first attempt, this value is 0. This number includes attempts where the task failed due to 5XX error codes and never reached the execution phase.
 *  - X-CloudTasks-TaskExecutionCount	The total number of times that the task has received a response from the handler. Since Cloud Tasks deletes the task once a successful response has been received, all previous handler responses were failures. This number does not include failures due to 5XX error codes.
 *  - X-CloudTasks-TaskETA	The schedule time of the task, specified in seconds since January 1st 1970.
 *
 * Last-update: 2026-12
 * @type {RESTFul}
 */
// Task to use in background
use Google\Cloud\Tasks\V2\AppEngineHttpRequest;
use Google\Cloud\Tasks\V2\AppEngineRouting;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Google\Cloud\Tasks\V2\CreateTaskRequest;
use Google\Cloud\Tasks\V2\HttpMethod;
use Google\Cloud\Tasks\V2\Task;


/**
 * Class API
 *
 * Creates a Cloud Tasks (App Engine) task that calls the path that follows /queue/ in this application.
 */
class API extends RESTful
{
    /** Prefixes (upper case, after HTTP_ and with - instead of _) of the X-* headers that are never forwarded to the task */
    const QUEUE_FORBIDDEN_HEADER_PREFIXES = ['X-APPENGINE-','X-GOOGLE-','X-FORWARDED-','X-CLOUD-','X-CLOUDTASKS-'];
    /** Headers (upper case) never forwarded to the task */
    const QUEUE_FORBIDDEN_HEADERS = ['X-CF-QUEUE-KEY'];

    /**
     * Creates a Cloud Tasks task for the path that follows /queue/.
     *
     * Checks the key of the queue (X-CF-QUEUE-KEY), rejects the removed interactive mode, takes project, region and
     * queue from the server configuration, adds the cloudframework_queued* markers, forwards only application X-*
     * headers and creates the task. In queued mode the response contains the queued url, method, project, region,
     * queue, service and the data sent.
     *
     * @return bool false if any error.
     */
    function main()
    {

        //region INIT $response, Cors and unset [_raw_input_] form data
        $response=[];
        $this->sendCorsHeaders();
        if(isset($this->formParams['_raw_input_'])) unset($this->formParams['_raw_input_']);
        $this->addCodeLib('queue-key-not-configured','The queue key is not configured in this server.',503);
        $this->addCodeLib('queue-task-not-created','Cloud Tasks could not create the task.',503);
        //endregion

        //region REMOVE the markers of a queued call sent by the caller
        // since 8.5.32: the caller can not send cloudframework_queued*: they are set below, only for the task. Their presence
        // in the request would also turn the errors of this call into a 200 (RESTful::send()).
        foreach (array_keys($this->formParams) as $_param)
            if(is_string($_param) && strpos($_param,'cloudframework_queued') === 0) unset($this->formParams[$_param]);
        //endregion

        //region VERIFY the key of the queue (X-CF-QUEUE-KEY). Since 8.5.32 only the servers of the application can enqueue
        if(!$this->checkQueueKey()) return false;
        //endregion

        //region REJECT _interactive and IGNORE _extra_headers (removed in 8.5.32)
        if (array_key_exists('_interactive', $this->formParams))
            return $this->setErrorFromCodelib('params-error','interactive mode has been removed');
        unset($this->formParams['_extra_headers']);
        //endregion

        //region VERIFY PROJECT_ID,LOCATION_ID,QUEUE_ID or return error if they can not be set
        // 8.5.30: taken only from the environment. The caller can no longer choose the project, region or queue
        // (_project_id, _location_id and _queue_id are ignored and not forwarded to the queued call).
        // 8.5.32: the queue is the config-var core.queue.queue_id (it can change per worker with the config condition
        // beginurl:) or, without it, the env var QUEUE_ID.
        foreach (['_project_id','_location_id','_queue_id'] as $_ignored) unset($this->formParams[$_ignored]);

        if(!$project_id = getenv('PROJECT_ID'))
            return($this->setErrorFromCodelib('system-error','missing PROJECT_ID env_var'));

        if(!$location_id = getenv('LOCATION_ID'))
            return($this->setErrorFromCodelib('system-error','missing LOCATION_ID env_var'));

        if(!$queue_id = $this->getQueueId())
            return($this->setErrorFromCodelib('system-error','missing or wrong core.queue.queue_id config-var or QUEUE_ID env_var'));
        //endregion

        //region SET $task_params with formParams and [cloudframework_queued],[cloudframework_queued_id],[cloudframework_queued_ip],[cloudframework_queued_fingerprint] variables
        // since 8.5.32 in a copy: $this->formParams of this call never carries the markers
        $task_params = $this->formParams;
        $task_params['cloudframework_queued'] = true;
        $task_params['cloudframework_queued_id'] = uniqid('queue', true);
        $task_params['cloudframework_queued_ip'] = $this->core->system->ip;
        $task_params['cloudframework_queued_fingerprint'] = json_encode($this->core->system->getRequestFingerPrint(), JSON_PRETTY_PRINT);
        //endregion

        //region SET $_url and VERIFY the call initial call includes /queue but no /queue/queue to avoid infinite loop
        if(strpos($this->core->system->url['url_uri'],'/queue/')===false)
            return $this->setErrorFromCodelib('params-error','call does not include /queue/. pattern');
        if(strpos($this->core->system->url['url_uri'],'/queue/queue')===0)
            return $this->setErrorFromCodelib('params-error','call does not allow /queue/queue. pattern');
        $_url = str_replace('/queue/', '/', ($this->core->system->url['url_uri']));
        //endregion

        //region ADD in $_url for GET Calls "cloudframework_queued=1&cloudframework_queued_id={$task_params['cloudframework_queued_id']}&cloudframework_queued_ip={$task_params['cloudframework_queued_ip']}"
        // Add special vars to the url if the method is not POST,PUT,PATCH
        if(!in_array($this->method,["POST","PUT","PATCH"])) {
            $_url.=(strpos($_url,'?'))?'&':'?';
            $_url.="cloudframework_queued=1&cloudframework_queued_id={$task_params['cloudframework_queued_id']}&cloudframework_queued_ip=".rawurlencode((string)$task_params['cloudframework_queued_ip']);
        }
        //endregion

        //region INIT $httpRequest (as object of AppEngineHttpRequest) and SET setRelativeUri($_utl)
        $httpRequest = new AppEngineHttpRequest();
        $httpRequest->setRelativeUri($_url);
        //endregion

        //region SET $payload and $httpRequest->setHttpMethod(..) based on the method to prepare
        $payload = json_encode($task_params);

        // POST is the default HTTP method, but any HTTP method can be used.
        switch ($this->method) {
            case "GET":
                $httpRequest->setHttpMethod(HttpMethod::GET);
                break;
            case "POST":
                $httpRequest->setHttpMethod(HttpMethod::POST);
                // Setting a body value is only compatible with HTTP POST and PUT requests.
                if (isset($payload)) {
                    $httpRequest->setBody($payload);
                }
                break;
            case "PUT":
                $httpRequest->setHttpMethod(HttpMethod::PUT);
                // Setting a body value is only compatible with HTTP POST and PUT requests.
                if (isset($payload)) {
                    $httpRequest->setBody($payload);
                }
                break;
            case "PATCH":
                $httpRequest->setHttpMethod(HttpMethod::PATCH);
                // Setting a body value is only compatible with HTTP POST and PUT requests.
                if (isset($payload)) {
                    $httpRequest->setBody($payload);
                }
                break;
            case "DELETE":
                $httpRequest->setHttpMethod(HttpMethod::DELETE);
                break;
            case "OPTIONS":
                $httpRequest->setHttpMethod(HttpMethod::OPTIONS);
                break;
        }
        //endregion

        //region ADD to $httpRequest the application X-* headers of this call (since 8.5.32 _extra_headers is ignored)
        $httpRequest->setHeaders($this->getQueueHeadersToForward());
        //endregion

        //region EVALUATE TO SET $task_params['_appengine_service'] to redirect to the right microservice
        // Route to the service when _appengine_service form params is sent.
        $_appengine_service = (isset($this->formParams['_appengine_service']))?$this->formParams['_appengine_service']:null;
        if($_appengine_service) {
            if(!is_string($_appengine_service) || !preg_match('/^[a-z0-9-]{1,63}$/', $_appengine_service))
                return $this->setErrorFromCodelib('params-error','wrong _appengine_service');
            $appEngineRouting = new AppEngineRouting();
            $appEngineRouting->setService($_appengine_service);
            $httpRequest->setAppEngineRouting($appEngineRouting);
            $task_params['cloudframework_queued_service'] = $_appengine_service;
        }
        //endregion

        //region CREATE $task and evaluate to add $this->formParams['_at_seconds'] in the configuration
        // since 8.5.32 any error of Cloud Tasks (client or createTask) is answered with 503 queue-task-not-created
        try {
            $parent = CloudTasksClient::queueName($project_id,$location_id,$queue_id);
            $tasksClient = new CloudTasksClient();
            $task = new Task();

            $task->setAppEngineHttpRequest($httpRequest);
            if(isset($this->formParams['_at_seconds']) && is_numeric($this->formParams['_at_seconds']) && $this->formParams['_at_seconds'] > 0){
                $timestamp = new Google\Protobuf\Timestamp();
                $timestamp->setSeconds(time() + (int)$this->formParams['_at_seconds']);
                $timestamp->setNanos(0);
                $task->setScheduleTime($timestamp);
            }
            //endregion

            //region CALL $client->createTask($queueName, $task) and FEED $responseTask
            $request = (new CreateTaskRequest())
                ->setParent($parent)
                ->setTask($task)
                ->setResponseView(Task\View::FULL);
            $responseTask = $tasksClient->createTask($request);
            $this->core->logs->add('Task created: '.$responseTask->getName(),'task_created');
        } catch (\Throwable $e) {
            // the detail goes only to the log of the server: the caller receives a short message
            $this->core->logs->add(['queue'=>$queue_id,'url'=>$_url,'error'=>get_class($e).': '.substr($e->getMessage(),0,300)],'queue_task_not_created','error');
            return $this->setErrorFromCodelib('queue-task-not-created','Cloud Tasks could not create the task');
        }
        //endregion

        //region UPDATE $response
        $response['url_queued'] = $_url;
        $response['method'] = $this->method;
        $response['interative'] = false;
        $response['PROJECT_ID'] = $project_id;
        $response['LOCATION_ID'] = $location_id;
        $response['QUEUE_ID'] = $queue_id;
        $response['service'] = $_appengine_service??'default';
        $response['data_sent'] = $task_params;
        //endregion

        //region SEND $response to returnData and RETURN true
        return $this->addReturnData($response);
        //endregion

    }

    /**
     * Since 8.5.32: verifies the header X-CF-QUEUE-KEY against the key of the server (CoreSecurity::getQueueKey()).
     * Without a usable key in the server every call is rejected (503 queue-key-not-configured). A missing or wrong
     * header is 401 security-error. The key is never logged nor returned.
     * @return bool
     */
    private function checkQueueKey(): bool
    {
        $key = $this->core->security->getQueueKey($reason);
        if(!$key) {
            $this->core->logs->add('the queue key is '.$reason.': set the env var CF_QUEUE_KEY (or the config-var core.queue.key) with at least '.CoreSecurity::QUEUE_KEY_MIN_LENGTH.' characters','queue_key_not_configured','error');
            $this->setErrorFromCodelib('queue-key-not-configured', ($reason==='too-short')
                ? 'the queue key of this server is shorter than '.CoreSecurity::QUEUE_KEY_MIN_LENGTH.' characters: set CF_QUEUE_KEY with a longer key'
                : 'set the env var CF_QUEUE_KEY (or the config-var core.queue.key) in this server');
            return false;
        }
        $header = $_SERVER['HTTP_X_CF_QUEUE_KEY'] ?? '';
        if(!is_string($header) || $header === '' || !hash_equals($key, $header)) {
            $this->core->logs->add(['ip'=>$this->core->system->ip,'header'=>($header==='' ? 'missing' : 'wrong')],'queue_key_rejected','warning');
            $this->setErrorFromCodelib('security-error','missing or wrong X-CF-QUEUE-KEY header');
            return false;
        }
        return true;
    }

    /**
     * Since 8.5.32: the queue where the task is created: the config-var core.queue.queue_id or, without it, the env var
     * QUEUE_ID. Never a parameter of the caller.
     * @return string|null null when it is not configured or it is not a valid queue id
     */
    private function getQueueId(): ?string
    {
        $queue_id = $this->core->config->get('core.queue.queue_id');
        if(!is_string($queue_id) || trim($queue_id) === '') $queue_id = getenv('QUEUE_ID');
        $queue_id = is_string($queue_id) ? trim($queue_id) : '';
        return preg_match('/^[A-Za-z0-9-]{1,100}$/', $queue_id) ? $queue_id : null;
    }

    /**
     * Since 8.5.32: the X-* headers of this call that the task forwards to the endpoint: the application headers
     * (X-DS-TOKEN, X-WEB-KEY, ...). Never the headers of the platform (QUEUE_FORBIDDEN_HEADER_PREFIXES) nor
     * X-CF-QUEUE-KEY. Unlike RESTful::getHeadersToResend(), no header can be added by the caller.
     * @return array [header=>value]
     */
    private function getQueueHeadersToForward(): array
    {
        $ret = [];
        foreach ($_SERVER as $key => $value) {
            if(!is_string($key) || strpos($key, 'HTTP_X_') !== 0 || !is_string($value)) continue;
            if(preg_match('/[\r\n]/', $value)) continue;
            $header = str_replace('_', '-', substr($key, 5));
            if(in_array($header, self::QUEUE_FORBIDDEN_HEADERS, true)) continue;
            foreach (self::QUEUE_FORBIDDEN_HEADER_PREFIXES as $prefix)
                if(strpos($header, $prefix) === 0) continue 2;
            $ret[$header] = $value;
        }
        return $ret;
    }
}
