<?php

class RedisCampaignCache
{
    private static ?Redis $redis = null;
    private static bool $initialized = false;

    public static function getRedis(): ?Redis
    {
        if (self::$initialized) return self::$redis;
        self::$initialized = true;
        
        try {
            if (!class_exists('Redis')) return null;
            $redisConfig = require __DIR__ . '/../config/redis.php';
            self::$redis = new Redis();
            $timeout = isset($redisConfig['timeout']) ? $redisConfig['timeout'] : 2.0;
            if (@self::$redis->connect($redisConfig['host'], $redisConfig['port'], $timeout)) {
                if (!empty($redisConfig['password'])) self::$redis->auth($redisConfig['password']);
                self::$redis->select(7); // DB 7 dedicated for campaigns tracking
                self::$redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_JSON);
            } else {
                self::$redis = null;
            }
        } catch (Throwable $e) {
            self::$redis = null;
        }
        return self::$redis;
    }

    public static function getCampaignMeta(int $campaign_id, PgMysqli $conn): array
    {
        $redis = self::getRedis();
        $key = "campaign:{$campaign_id}:meta";
        if ($redis) {
            try {
                $meta = $redis->get($key);
                if ($meta && is_array($meta)) return $meta;
            } catch (Throwable $e) {}
        }

        // Fallback to DB
        $res = $conn->query("SELECT mail_subject, mail_body FROM campaign_master WHERE campaign_id = $campaign_id LIMIT 1");
        $meta = $res ? $res->fetch_assoc() : null;
        $meta = $meta ?: ['mail_subject' => '', 'mail_body' => ''];
        
        if ($redis) {
            try {
                $redis->setex($key, 86400, $meta); // Cache for 24 hours
            } catch (Throwable $e) {}
        }
        return $meta;
    }

    public static function getSmtpAccount(PgMysqli $conn): ?array
    {
        $redis = self::getRedis();
        $key = "smtp_pool:active";
        if ($redis) {
            try {
                $pool = $redis->get($key);
                if ($pool && is_array($pool) && count($pool) > 0) {
                    return $pool[array_rand($pool)]; // Return a random active account 
                }
            } catch (Throwable $e) {}
        }

        // Fallback to DB
        $res = $conn->query("SELECT sa.id AS acc_id, sa.email AS acc_email, sa.password AS acc_pass, ss.host AS smtp_host, ss.port AS smtp_port, ss.encryption AS smtp_encryption FROM smtp_accounts sa JOIN smtp_servers ss ON sa.smtp_server_id = ss.id WHERE sa.is_active = 1");
        if (!$res || $res->num_rows === 0) return null;
        
        $pool = [];
        while ($row = $res->fetch_assoc()) $pool[] = $row;
        
        if ($redis && count($pool) > 0) {
            try {
                $redis->setex($key, 300, $pool); // Cache for 5 mins
            } catch (Throwable $e) {}
        }
        return count($pool) > 0 ? $pool[array_rand($pool)] : null;
    }

    public static function incrementSent(int $campaign_id, int $smtp_id): void
    {
        $redis = self::getRedis();
        if (!$redis) return;
        try {
            // Because serializer is JSON, HINCRBY might have issues with strict json serialization if not careful,
            // but Redis arrays are handled fine. Actually, if OPT_SERIALIZER is JSON, hIncrBy parses as json and increments?
            // Wait, PHPRedis JSON serializer breaks HINCRBY because the value "1" is stored as "1" (int) but read back as string.
            // Let's use raw increments instead of hashes to be completely safe with JSON serializer OR turn it off for this instance.
            // Let's use standard keys.
            $redis->incr("campaign:{$campaign_id}:stats:sent");
            $redis->incr("campaign:{$campaign_id}:stats:processed");
            $redis->sAdd("campaigns:active_sync", $campaign_id);
            
            if ($smtp_id > 0) {
                $redis->incr("smtp:{$smtp_id}:stats:sent");
                $redis->sAdd("smtps:active_sync", $smtp_id);
            }
        } catch (Throwable $e) {}
    }

    public static function incrementFailed(int $campaign_id): void
    {
        $redis = self::getRedis();
        if (!$redis) return;
        try {
            $redis->incr("campaign:{$campaign_id}:stats:failed");
            $redis->incr("campaign:{$campaign_id}:stats:processed");
            $redis->sAdd("campaigns:active_sync", $campaign_id);
        } catch (Throwable $e) {}
    }
    
    public static function getLiveCampaignStats(int $campaign_id): array
    {
        $redis = self::getRedis();
        if (!$redis) return [];
        try {
            $stats = [
                'sent_emails' => (int)$redis->get("campaign:{$campaign_id}:stats:sent"),
                'failed_emails' => (int)$redis->get("campaign:{$campaign_id}:stats:failed"),
                'processed' => (int)$redis->get("campaign:{$campaign_id}:stats:processed")
            ];
            return $stats;
        } catch (Throwable $e) {
            return [];
        }
    }
    
    // Function used by cron to flush stats to DB and reset
    public static function flushStatsToDB(PgMysqli $conn): void
    {
        $redis = self::getRedis();
        if (!$redis) return;
        
        try {
            $campaigns = $redis->sMembers("campaigns:active_sync");
            if (is_array($campaigns)) {
                foreach ($campaigns as $cid) {
                    $sent = (int)$redis->getSet("campaign:{$cid}:stats:sent", 0);
                    $failed = (int)$redis->getSet("campaign:{$cid}:stats:failed", 0);
                    $processed = (int)$redis->getSet("campaign:{$cid}:stats:processed", 0);
                    
                    if ($sent > 0 || $failed > 0 || $processed > 0) {
                        $q = "UPDATE campaign_status SET 
                              sent_emails = sent_emails + $sent, 
                              failed_emails = failed_emails + $failed, 
                              pending_emails = GREATEST(0, pending_emails - $processed) 
                              WHERE campaign_id = " . intval($cid);
                        $conn->query($q);
                    } else {
                        // Remove from active sync if no activity
                        $redis->sRem("campaigns:active_sync", $cid);
                    }
                }
            }
            
            $smtps = $redis->sMembers("smtps:active_sync");
            if (is_array($smtps)) {
                foreach ($smtps as $sid) {
                    $sent = (int)$redis->getSet("smtp:{$sid}:stats:sent", 0);
                    if ($sent > 0) {
                        $conn->query("UPDATE smtp_accounts SET sent_today = sent_today + $sent, total_sent = total_sent + $sent WHERE id = " . intval($sid));
                    } else {
                        $redis->sRem("smtps:active_sync", $sid);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log("[RedisCampaignCache] Sync failed: " . $e->getMessage());
        }
    }
}
