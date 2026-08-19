<?php
/**
 * BackgroundProcess - Helper class to launch scripts in the background
 */
class BackgroundProcess {
    /**
     * Launch a PHP script in the background
     * 
     * @param string $php PHP binary path
     * @param string $script Script path
     * @param array $params Key => value parameters to pass as --key=value or just value if numeric key
     * @param string $logFile File to redirect output to
     * @return int PID of the launched process
     */
    public static function execute($php, $script, $params = [], $logFile = '/dev/null') {
        $argStr = '';
        foreach ($params as $key => $val) {
            if (is_numeric($key)) {
                $argStr .= ' ' . escapeshellarg($val);
            } else {
                $argStr .= ' --' . $key . '=' . escapeshellarg((string)$val);
            }
        }
        
        $cmd = sprintf(
            'nohup %s %s%s > %s 2>&1 & echo $!',
            escapeshellarg($php),
            escapeshellarg($script),
            $argStr,
            escapeshellarg((string)$logFile)
        );
        
        $debugLog = __DIR__ . '/../logs/background_debug.log';
        $logEntry = "[" . date('Y-m-d H:i:s') . "] Executing: $cmd\n";
        file_put_contents($debugLog, $logEntry, FILE_APPEND);
        
        $pid = trim(shell_exec($cmd));
        file_put_contents($debugLog, "[" . date('Y-m-d H:i:s') . "] Resulting PID: $pid\n", FILE_APPEND);
        return (int)$pid;
    }

    /**
     * Prepare for background processing by closing DB connections and finishing request
     */
    public static function prepareForBackground($conn = null) {
        if ($conn instanceof PgMysqli) {
            @$conn->close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }
    
    /**
     * Check if a process is still running
     */
    public static function isRunning($pid) {
        if ($pid <= 0) return false;
        return file_exists('/proc/' . (int)$pid);
    }
}
