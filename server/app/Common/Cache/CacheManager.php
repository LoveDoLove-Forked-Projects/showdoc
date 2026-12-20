<?php

namespace App\Common\Cache;

use App\Common\Helper\Env;

class CacheManager
{
    /** 文件缓存两次清扫之间的最小间隔（秒） */
    private const FILE_GC_INTERVAL = 3600;

    /** 一次清扫最多检查的缓存文件数 */
    private const FILE_GC_BATCH = 2000;

    private static ?CacheManager $instance = null;
    /** @var \Redis|\RedisCluster|null */
    private $redis = null;

    private function __construct()
    {
        $host = Env::get('REDIS_HOST', '');
        if ($host === '') {
            return;
        }

        try {
            if (!extension_loaded('redis')) {
                return;
            }
            $redis = new \Redis();
            $host  = Env::get('REDIS_HOST', '127.0.0.1');
            $port  = Env::get('REDIS_PORT', 6379);
            $redis->connect($host, (int) $port, 1.0);
            $this->redis = $redis;
        } catch (\Throwable $e) {
            $this->redis = null;
        }
    }

    public static function getInstance(): CacheManager
    {
        if (self::$instance instanceof CacheManager) {
            return self::$instance;
        }

        self::$instance = new CacheManager();
        return self::$instance;
    }

    public function get(string $key)
    {
        if ($this->redis instanceof \Redis) {
            try {
                $value = $this->redis->get($key);
                if ($value !== false) {
                    return json_decode($value, true);
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->fileGet($key);
    }

    public function set(string $key, $value, int $ttl = 86400): bool
    {
        if ($this->redis instanceof \Redis) {
            try {
                $serialized = json_encode($value, JSON_UNESCAPED_UNICODE);
                if ($this->redis->setex($key, $ttl, $serialized)) {
                    return true;
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->fileSet($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        $result = false;

        if ($this->redis instanceof \Redis) {
            try {
                $result = $this->redis->del($key) > 0;
            } catch (\Throwable $e) {
            }
        }

        $fileResult = $this->fileDelete($key);

        return $result || $fileResult;
    }

    public function isEnabled(): bool
    {
        return $this->redis instanceof \Redis;
    }

    public function getRedis(): ?\Redis
    {
        return $this->redis instanceof \Redis ? $this->redis : null;
    }

    private static function getCacheDir(): string
    {
        $runtimePath = defined('RUNTIME_PATH') ? RUNTIME_PATH : dirname(__DIR__, 2) . '/Runtime/';
        $dir = $runtimePath . 'cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    private static function getCachePath(string $key): string
    {
        return self::getCacheDir() . DIRECTORY_SEPARATOR . md5($key) . '.json';
    }

    private function fileGet(string $key)
    {
        $file = self::getCachePath($key);
        if (!file_exists($file)) {
            return null;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['expire_at'], $data['value'])) {
            return null;
        }

        if ($data['expire_at'] > 0 && $data['expire_at'] <= time()) {
            @unlink($file);
            return null;
        }

        return $data['value'];
    }

    private function fileSet(string $key, $value, int $ttl): bool
    {
        $file = self::getCachePath($key);
        $data = [
            'expire_at' => $ttl > 0 ? time() + $ttl : 0,
            'value'     => $value,
        ];
        $result = @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false;
        self::sweepExpiredFiles();
        return $result;
    }

    /**
     * 清扫过期的文件缓存。
     *
     * 文件驱动只在读取时删除过期文件，访客输对项目密码后不再回访，令牌文件就一直留在目录里。
     * 这里在写入时顺带清扫：用 _gc_time 记录上次清扫时间做节流，单次最多检查 FILE_GC_BATCH 个文件。
     * 目录读取顺序无保证且单次有上限，属尽力而为：目录很大时分多轮才清得完，不保证每一轮都清到最老的文件。
     * 任何失败都不影响写入。用 Redis 时不会走到这里（setex 到期由 Redis 自己清理）。
     */
    private static function sweepExpiredFiles(): void
    {
        $dir = self::getCacheDir();
        $stamp = $dir . DIRECTORY_SEPARATOR . '_gc_time';
        $last = @file_get_contents($stamp);
        if (is_numeric($last) && time() - (int) $last < self::FILE_GC_INTERVAL) {
            return;
        }

        // 先写时间戳再清扫：闸门不是原子的，并发时可能有少数请求同时进入清扫，但时间戳已更新，不会持续扩散
        @file_put_contents($stamp, (string) time());

        $handle = @opendir($dir);
        if ($handle === false) {
            return;
        }

        $now = time();
        $checked = 0;
        while ($checked < self::FILE_GC_BATCH && ($name = readdir($handle)) !== false) {
            if (substr($name, -5) !== '.json') {
                continue;
            }
            $checked++;

            $file = $dir . DIRECTORY_SEPARATOR . $name;
            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }

            // 结构不认识的文件不动，与 fileGet 的判定口径一致
            $data = json_decode($content, true);
            if (!is_array($data) || !isset($data['expire_at'], $data['value'])) {
                continue;
            }
            if ($data['expire_at'] > 0 && $data['expire_at'] <= $now) {
                @unlink($file);
            }
        }
        closedir($handle);
    }

    private function fileDelete(string $key): bool
    {
        $file = self::getCachePath($key);
        if (file_exists($file)) {
            return @unlink($file);
        }
        return false;
    }
}
