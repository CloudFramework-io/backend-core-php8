<?php
// CLOUD Documentum:
//   DevGroup: /cf/products/cloud-development
//   Solution: backend-core-php8
//   DevUnit: /cloud-development/frameworks/php
//   Activities: 4853987413327872
/**
 * Since 8.5.44: tells the requests that arrive through your load balancer from the ones that reach App Engine directly
 * (https://{service}-dot-{project}.appspot.com, or the Google front ends with your Host), which skip Cloud Armor.
 *
 * The load balancer adds the header Cf-Edge-Key with a secret random key. The application only knows its SHA-256.
 * dispatcher.php runs it before anything else, so it can not use Core7, the autoload, the cache nor the network.
 *
 * OFF by default: without these environment variables dispatcher.php does not even load this file.
 *   CF_EDGE_MODE        off | log | enforce. log writes a line for each direct request and lets it go on; enforce
 *                       answers 403.
 *   CF_EDGE_KEY_SHA256  SHA-256 of the key (64 hex characters), or two separated by a comma while the key is rotated.
 *   CF_EDGE_LOCAL_TEST  "1" runs it in a local server, to test it. Ignored in App Engine, Cloud Run and Cloud Functions.
 *
 * It only acts in App Engine, the only runtime that removes the X-Appengine-* headers a caller writes.
 *
 * When in doubt it never blocks: an unknown mode or any malformed hash behaves as off (with a log line, at most one
 * every NOTICE_SECONDS per instance), and any exception lets the request go on.
 * @package Core.edge
 */
class CoreEdgeGuard
{
    const MODES = ['off','log','enforce'];
    const MAX_KEY_LENGTH = 512;
    const NOTICE_SECONDS = 300;
    /** SHA-256 of the empty string: configuring it is always a mistake when the hash was calculated */
    const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** @var array|null what run() returned for this request; null when the guard did not act. Never the key nor its hash */
    public static ?array $result = null;

    /**
     * Called by dispatcher.php. It ends the request with a 403 only in mode enforce.
     * @return void
     */
    public static function dispatch(): void
    {
        if(!self::applies($_SERVER, getenv())) return;
        self::$result = self::run($_SERVER, getenv('CF_EDGE_MODE'), getenv('CF_EDGE_KEY_SHA256'), (string)(getenv('GOOGLE_CLOUD_PROJECT') ?: getenv('PROJECT_ID')));

        // In every mode: getHeaders() returns all the HTTP_* and the key could end in a response or in a log
        unset($_SERVER['HTTP_CF_EDGE_KEY'], $_ENV['HTTP_CF_EDGE_KEY']);

        if(self::$result['block']) {
            http_response_code(403);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            echo '{"success":false,"status":403,"code":"forbidden"}';
            exit;
        }
    }

    /**
     * Pure function: whether the guard acts in this runtime: App Engine, or a local server with CF_EDGE_LOCAL_TEST=1.
     * @param array $server $_SERVER
     * @param array $env getenv()
     * @return bool
     */
    public static function applies(array $server, array $env): bool
    {
        $has = fn(string $var): bool => array_key_exists($var, $server) || array_key_exists($var, $env);
        if($has('GAE_SERVICE')) return true;
        return !$has('K_SERVICE') && !$has('FUNCTION_TARGET') && ($env['CF_EDGE_LOCAL_TEST'] ?? '') === '1';
    }

    /**
     * Pure function: the effective configuration.
     * @param mixed $mode value of CF_EDGE_MODE (false when it does not exist)
     * @param mixed $hashes value of CF_EDGE_KEY_SHA256
     * @return array ['mode'=>string,'hashes'=>string[],'problem'=>null|'unknown-mode'|'invalid-key-hash'] with a problem, mode is off
     */
    public static function config(mixed $mode, mixed $hashes): array
    {
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';
        // an unquoted off in app.yaml arrives as false
        if($mode === '' || $mode === 'false') $mode = 'off';
        $known = in_array($mode, self::MODES, true);

        $valid = [];
        $items = is_string($hashes) && trim($hashes) !== '' ? explode(',', $hashes) : [];
        $well_formed = count($items) === 1 || count($items) === 2;
        foreach ($items as $item) {
            $item = strtolower(trim($item));
            if(!preg_match('/^[0-9a-f]{64}$/D', $item) || $item === self::EMPTY_SHA256) $well_formed = false;
            else $valid[] = $item;
        }
        // One malformed hash invalidates both: in the middle of a rotation, using only the other would block the load balancer
        if(!$well_formed) $valid = [];

        $problem = !$known ? 'unknown-mode' : ($mode !== 'off' && !$well_formed ? 'invalid-key-hash' : null);
        return ['mode' => $problem === null ? $mode : 'off', 'hashes' => $valid, 'problem' => $problem];
    }

    /**
     * Pure function: whether the request arrives by an allowed way. It does not look at the mode.
     *   key:    absent | unverified (no hash configured) | match-1 | match-2 (which hash) | invalid
     *   reason: edge-key | queue | cron | appengine-internal | direct | direct-invalid-key
     * @param array $server $_SERVER
     * @param array $config what config() returns
     * @return array ['allow'=>bool,'reason'=>string,'key'=>string]
     */
    public static function decide(array $server, array $config): array
    {
        $key = self::keyStatus($server['HTTP_CF_EDGE_KEY'] ?? null, $config['hashes'] ?? []);
        $queue = $server['HTTP_X_APPENGINE_QUEUENAME'] ?? null;

        if($key === 'match-1' || $key === 'match-2') $reason = 'edge-key';
        elseif(is_string($queue) && $queue !== '') $reason = 'queue';
        elseif(($server['HTTP_X_APPENGINE_CRON'] ?? null) === 'true') $reason = 'cron';
        elseif(self::isInternalCall($server)) $reason = 'appengine-internal';
        else return ['allow' => false, 'reason' => $key === 'invalid' ? 'direct-invalid-key' : 'direct', 'key' => $key];
        return ['allow' => true, 'reason' => $reason, 'key' => $key];
    }

    /** Pure function: see decide() */
    private static function keyStatus(mixed $key, array $hashes): string
    {
        if($key === null || $key === '') return 'absent';
        if(!$hashes) return 'unverified';
        if(!is_string($key) || strlen($key) > self::MAX_KEY_LENGTH) return 'invalid';
        $received = hash('sha256', $key);
        foreach (array_values($hashes) as $i => $hash) if(hash_equals($hash, $received)) return 'match-'.($i + 1);
        return 'invalid';
    }

    /**
     * Pure function: calls of App Engine to the instance (start, stop, warmup and inbound mail). The path is not enough,
     * because anybody can ask for it: the internal IP 0.1.0.x that App Engine writes in X-Appengine-User-Ip is required
     * too (0.0.0.0/8 is not routable: nobody outside can have it).
     */
    private static function isInternalCall(array $server): bool
    {
        if(!preg_match('/^0\.1\.0\.\d{1,3}$/D', self::clientIP($server))) return false;
        $path = self::path($server);
        return match ($server['REQUEST_METHOD'] ?? '') {
            'GET' => in_array($path, ['/_ah/warmup','/_ah/start','/_ah/stop'], true),
            'POST' => $path === '/_ah/bounce' || preg_match('#^/_ah/mail/[^/]+$#D', $path) === 1,
            default => false,
        };
    }

    /** Pure function: the IP given by the platform or, in a local server, REMOTE_ADDR. '' when it is not an IP */
    private static function clientIP(array $server): string
    {
        $ip = $server['HTTP_X_APPENGINE_USER_IP'] ?? $server['REMOTE_ADDR'] ?? '';
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    /** Pure function: the path as it arrived, without query nor fragment */
    private static function path(array $server): string
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';
        return substr($uri, 0, strcspn($uri, '?#'));
    }

    /**
     * Pure function: a path that can be logged. Each segment with an email (also encoded) or with 40 characters or more
     * (it may be a token) is replaced by ***, and whatever is not printable ASCII by ?.
     * @param string $path
     * @return string
     */
    public static function maskPath(string $path): string
    {
        $path = substr($path, 0, strcspn($path, '?#'));
        $segments = array_map(function (string $segment): string {
            $decoded = $segment;
            for ($i = 0; $i < 4 && str_contains($decoded, '%'); $i++) $decoded = rawurldecode($decoded);
            return str_contains($decoded, '@') || strlen($segment) >= 40 ? '***' : $segment;
        }, explode('/', $path));
        return substr((string)preg_replace('/[^\x21-\x7e]/', '?', implode('/', $segments)), 0, 200);
    }

    /**
     * Pure function: the Cloud Logging entry of a direct request. Never the key, its hash nor any other header.
     * It is shorter than 1024 bytes, the size from which php-fpm may split the line.
     * @param array $server $_SERVER
     * @param array $decision what decide() returns
     * @param string $mode log | enforce
     * @param string $project GCP project, to link the entry with the request log
     * @return array
     */
    public static function logEntry(array $server, array $decision, string $mode, string $project = ''): array
    {
        $method = $server['REQUEST_METHOD'] ?? '';
        $host = is_string($server['HTTP_HOST'] ?? null) ? $server['HTTP_HOST'] : '';
        $entry = [
            'severity' => $mode === 'enforce' ? 'WARNING' : 'NOTICE',
            'message' => 'CF_EDGE_DIRECT',
            'component' => 'edge-guard',
            'mode' => $mode,
            'blocked' => $mode === 'enforce',
            'reason' => $decision['reason'],
            'method' => is_string($method) && preg_match('/^[A-Z]{1,10}$/D', $method) ? $method : 'other',
            'host' => preg_match('/^[A-Za-z0-9.:\-]{1,120}$/D', $host) ? strtolower($host) : 'invalid',
            'path' => self::maskPath(self::path($server)),
            'ip' => self::clientIP($server),
        ];
        $trace = $server['HTTP_X_CLOUD_TRACE_CONTEXT'] ?? '';
        if($project !== '' && is_string($trace) && preg_match('/^[0-9a-f]{32}(?=$|\/)/D', $trace, $m))
            $entry['logging.googleapis.com/trace'] = "projects/{$project}/traces/{$m[0]}";
        return $entry;
    }

    /**
     * Evaluates the request and logs what is needed. It never throws.
     * @param array $server $_SERVER
     * @param mixed $mode value of CF_EDGE_MODE
     * @param mixed $hashes value of CF_EDGE_KEY_SHA256
     * @param string $project GCP project
     * @param callable|null $write receives each log entry (null = stderr); a parameter for the tests
     * @param string|null $notice_dir folder of the notice marks (null = temporary folder)
     * @return array ['mode'=>string,'allow'=>bool,'reason'=>string,'key'=>string,'block'=>bool]
     */
    public static function run(array $server, mixed $mode, mixed $hashes, string $project = '', ?callable $write = null, ?string $notice_dir = null): array
    {
        $write ??= [self::class, 'write'];
        try {
            $config = self::config($mode, $hashes);
            $decision = self::decide($server, $config);
            if($config['problem'] !== null && self::noticeDue($config['problem'], $notice_dir ?? sys_get_temp_dir()))
                $write(['severity' => 'WARNING', 'message' => 'CF_EDGE_MISCONFIGURED', 'component' => 'edge-guard', 'reason' => $config['problem']]);
            if($config['mode'] !== 'off' && !$decision['allow'])
                $write(self::logEntry($server, $decision, $config['mode'], $project));
            return ['mode' => $config['mode']] + $decision + ['block' => $config['mode'] === 'enforce' && !$decision['allow']];
        } catch (\Throwable $e) {
            try {
                $write(['severity' => 'ERROR', 'message' => 'CF_EDGE_ERROR', 'component' => 'edge-guard', 'reason' => get_class($e)]);
            } catch (\Throwable) {
            }
            return ['mode' => 'off', 'allow' => true, 'reason' => 'error', 'key' => 'unverified', 'block' => false];
        }
    }

    /** One configuration notice every NOTICE_SECONDS per instance: without this limit there would be one per request */
    private static function noticeDue(string $problem, string $dir): bool
    {
        $file = "{$dir}/cf-edge-{$problem}";
        $last = is_file($file) ? (int)filemtime($file) : 0;
        if(time() - $last < self::NOTICE_SECONDS) return false;
        @touch($file);
        return true;
    }

    private static function write(array $entry): void
    {
        @file_put_contents('php://stderr', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
    }
}
