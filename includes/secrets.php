<?php
/**
 * 运行时配置读取层。
 *
 * 优先级：环境变量 > .private/runtime.php（或 CP_RUNTIME_CONFIG 指定文件）。
 * config.php 只读取本层返回的数组，不再保存任何明文凭据。
 */
defined('APP_ROOT') or exit('Forbidden');

/** 读取非空环境变量，未设置时返回 null。 */
function cp_env_string(string $name): ?string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? null : (string)$value;
}

/** 读取并缓存运行时配置。缺失关键项时直接终止，不回退到硬编码凭据。 */
function cp_runtime_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $config = [
        'db_host'     => 'localhost',
        'db_port'     => 3306,
        'db_name'     => '',
        'db_user'     => '',
        'db_pass'     => '',
        'db_prefix'   => 'cp_',
        'hmac_secret' => '',
    ];

    $file = cp_env_string('CP_RUNTIME_CONFIG');
    if ($file === null) {
        $file = APP_ROOT . '/.private/runtime.php';
    } elseif ($file !== '' && $file[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $file)) {
        // 相对路径按项目根目录解析。
        $file = APP_ROOT . '/' . ltrim(str_replace('\\', '/', $file), '/');
    }

    if ($file !== '' && is_file($file)) {
        $loaded = require $file;
        if (is_array($loaded)) {
            $db = (isset($loaded['db']) && is_array($loaded['db'])) ? $loaded['db'] : $loaded;
            if (isset($db['host']))    { $config['db_host']   = (string)$db['host']; }
            if (isset($db['port']))    { $config['db_port']   = (int)$db['port']; }
            if (isset($db['name']))    { $config['db_name']   = (string)$db['name']; }
            if (isset($db['user']))    { $config['db_user']   = (string)$db['user']; }
            if (isset($db['pass']))    { $config['db_pass']   = (string)$db['pass']; }
            if (isset($db['prefix']))  { $config['db_prefix'] = (string)$db['prefix']; }
            if (isset($loaded['hmac_secret'])) {
                $config['hmac_secret'] = (string)$loaded['hmac_secret'];
            }
        }
    }

    // 环境变量覆盖文件配置。
    $envMap = [
        'CP_DB_HOST'     => 'db_host',
        'CP_DB_PORT'     => 'db_port',
        'CP_DB_NAME'     => 'db_name',
        'CP_DB_USER'     => 'db_user',
        'CP_DB_PASS'     => 'db_pass',
        'CP_DB_PREFIX'   => 'db_prefix',
        'CP_HMAC_SECRET' => 'hmac_secret',
    ];
    foreach ($envMap as $envName => $key) {
        $value = cp_env_string($envName);
        if ($value === null) {
            continue;
        }
        $config[$key] = ($key === 'db_port') ? (int)$value : $value;
    }

    if ($config['db_name'] === '' || $config['db_user'] === '' || $config['hmac_secret'] === '') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit('运行时配置缺失。请配置 .private/runtime.php 或相应的 CP_DB_* / CP_HMAC_SECRET 环境变量。');
    }

    return $config;
}
