<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 4822239115739136, 4853987413327872
//region EDGE GUARD
// Since 8.5.44. OFF by default: without the environment variables CF_EDGE_MODE / CF_EDGE_KEY_SHA256 nothing is loaded.
// It only acts in App Engine. A missing or broken file never stops the request. See class/CoreEdgeGuard.php
if(getenv('CF_EDGE_MODE') || getenv('CF_EDGE_KEY_SHA256')) {
    try {
        @include_once __DIR__ . '/class/CoreEdgeGuard.php';
        CoreEdgeGuard::dispatch();
    } catch (\Throwable) {
        unset($_SERVER['HTTP_CF_EDGE_KEY'], $_ENV['HTTP_CF_EDGE_KEY']);
        @file_put_contents('php://stderr', '{"severity":"ERROR","message":"CF_EDGE_ERROR","component":"edge-guard","reason":"not-loaded"}'."\n");
    }
}
//endregion

//region CONTROL OPTIONS METHOD
if (($_SERVER['REQUEST_METHOD']??'')=='OPTIONS') {
    $_origin = ((array_key_exists('HTTP_ORIGIN',$_SERVER) && strlen($_SERVER['HTTP_ORIGIN'])) ? preg_replace('/\/$/', '', $_SERVER['HTTP_ORIGIN']) : '*');
    header("Access-Control-Allow-Origin: {$_origin}");
    header("Access-Control-Allow-Methods: *");
    header("Access-Control-Allow-Headers: *");
    header('Access-Control-Max-Age: 1000');
    header("HTTP/1.1 204 OK");
    exit();
}
//endregion

//region SET $_root_path and autoload
$_root_path = (strlen($_SERVER['DOCUMENT_ROOT'])) ? $_SERVER['DOCUMENT_ROOT'] : $_SERVER['PWD'];
// Autoload libraries
require_once  $_root_path.'/vendor/autoload.php';
//endregion

//region INIT $core = new Core7();
include_once(__DIR__ . "/Core7.php"); //
$core = new Core7();
$core->exitOnStartupError(); // since 8.5.13: mandatory cache keys
//endregion

//region SET $logger
// https://cloud.google.com/logging/docs/setup/php
use Google\Cloud\Logging\LoggingClient;
$logger = null;
$project_id = $core->config->get("core.gcp.logger.project_id")?:($core->config->get("core.gcp.project_id")?:getenv('PROJECT_ID'));
if($project_id && $core->is->production()) {
    // Allow to configure transport and project for logger. gRPC cause infinite recursion in PHP 8.3/8.4. Default is 'rest'
    $transport = ($core->config->get('core.logger.transport')=='grpc')?'grpc':'rest';
    $logger = LoggingClient::psrBatchLogger('app',['clientConfig'=>['projectId'=>$project_id,'transport'=>$transport]]);
}
//endregion

//region IF core.erp.platform_id READ user for service account.
if($core->config->get('core.erp.platform_id') && !$core->config->get('core.erp.user_id.'.$core->config->get('core.erp.platform_id'))) {
    $config_erp_user_tag = 'core.erp.user_id.'.$core->config->get('core.erp.platform_id');
    if(!($user = $core->cache->get($config_erp_user_tag))) {
        $core->logs->add('Because it is not in cache, execute $core->security->getGoogleEmailAccount() to get the default GCP user','CloudFrameWork.ERP');
        $user = $core->security->getGoogleEmailAccount();
        if($user) {
            $core->cache->set($config_erp_user_tag,$user);
        }
    }
    if($core->is->development() && !$user) {
        echo "You have configured core.erp.platform_id=".$core->config->get('core.erp.platform_id')."\n";
        echo "but you do not have an ACTIVE gcloud auth user. Execute 'gcloud auth login' to activate an account to be used as ERP user access\n";
        echo "-----\n\n";
        exit;
    }
    $core->config->set($config_erp_user_tag,$user);
    $core->logs->add("'{$config_erp_user_tag}' config var assigned for ERP user to [{$user}]",'CloudFrameWork.ERP');

}
//endregion

//region EVALUATE GOOGLE_APPLICATION_CREDENTIALS env_var
if($core->is->development() && !getenv('GOOGLE_APPLICATION_CREDENTIALS') && is_file($core->system->root_path.'/local_data/application_default_credentials.json'))
    putenv("GOOGLE_APPLICATION_CREDENTIALS={$core->system->root_path}/local_data/application_default_credentials.json");
//endregion

//region SET $datastore if $core->config->get('core.datastore.on') || $core->config->get('core.gcp.datastore.on')
// Load DataStoreClient to optimize calls
use Google\Cloud\Datastore\DatastoreClient;
$datastore = null;
$project_id = $core->config->get("core.gcp.datastore.project_id")?:($core->config->get("core.gcp.project_id")?:getenv('PROJECT_ID'));
if($project_id && ($core->config->get('core.datastore.on') || $core->config->get('core.gcp.datastore.on'))) {

    //2021-02-25: Fix to force rest transport instead of grpc because it crash for certain content.
    if(isset($_GET['_fix_datastore_transport'])) $core->config->set('core.datastore.transport','rest');
    $transport = ($core->config->get('core.datastore.transport')=='grpc')?'grpc':'rest';
    $datastore = new DatastoreClient(['transport'=>$transport,'projectId'=>$project_id]);
}
//endregion

//region RUN $core->dispatch();
$core->dispatch();
//endregion

//region EVALUATE ?__p GET parameter when we are in a script
// Apply performance parameter
// since 8.5.26 only when CoreSecurity::debugOutputAllowed() says so (local, or an IP of core.api.debug.allowed_ips)
if (isset($_GET['__p']) && $core->security->debugOutputAllowed()) {
    _print($core->__p->data['info']);

    if ($core->errors->lines)
        _print($core->errors->data);

    if ($core->logs->lines)
        _print($core->logs->data);
}
//endregion
