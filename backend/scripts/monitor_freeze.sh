#!/bin/bash
# Real-time Frontend Freeze Diagnostics
# Usage: bash monitor_freeze.sh
# This script monitors the system every 5 seconds and logs issues

LOG_FILE="/opt/lampp/htdocs/verify_emails/MailPilot_CRM_S/backend/logs/freeze_monitor.log"
ALERT_FILE="/opt/lampp/htdocs/verify_emails/MailPilot_CRM_S/backend/logs/freeze_alerts.log"

echo "========================================" | tee -a "$LOG_FILE"
echo "Frontend Freeze Monitor Started" | tee -a "$LOG_FILE"
echo "Time: $(date)" | tee -a "$LOG_FILE"
echo "========================================" | tee -a "$LOG_FILE"
echo ""

while true; do
    TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')
    
    # Check load average
    LOAD_AVG=$(uptime | awk -F'load average:' '{print $2}' | awk '{print $1}' | tr -d ',')
    CPU_COUNT=$(nproc)
    
    # Check PHP processes
    PHP_PROC_COUNT=$(ps aux | grep php | grep -v grep | wc -l)
    
    # Check MySQL connections
    MYSQL_CONN=$(mysql -u root -e "SHOW STATUS LIKE 'Threads_connected'" 2>/dev/null | tail -1 | awk '{print $2}')
    
    # Check for locked queries
    LOCKED_QUERIES=$(mysql -u root -e "SELECT COUNT(*) FROM information_schema.processlist WHERE STATE LIKE '%lock%'" 2>/dev/null | tail -1)
    
    # Check memory usage
    MEM_USED=$(free | grep Mem | awk '{printf "%.1f", ($3/$2) * 100}')
    
    # Log current status
    echo "[$TIMESTAMP]" >> "$LOG_FILE"
    echo "  Load: $LOAD_AVG (CPUs: $CPU_COUNT)" >> "$LOG_FILE"
    echo "  PHP Processes: $PHP_PROC_COUNT" >> "$LOG_FILE"
    echo "  MySQL Connections: $MYSQL_CONN" >> "$LOG_FILE"
    echo "  Locked Queries: $LOCKED_QUERIES" >> "$LOG_FILE"
    echo "  Memory Used: $MEM_USED%" >> "$LOG_FILE"
    
    # Alert conditions
    ALERT=""
    
    # High load
    if (( $(echo "$LOAD_AVG > $CPU_COUNT * 2" | bc -l) )); then
        ALERT="${ALERT}CRITICAL: Load ($LOAD_AVG) > 2x CPU count ($CPU_COUNT). "
    fi
    
    # Too many PHP processes
    if [ "$PHP_PROC_COUNT" -gt 50 ]; then
        ALERT="${ALERT}CRITICAL: $PHP_PROC_COUNT PHP processes (limit: 50). "
    fi
    
    # High memory
    if (( $(echo "$MEM_USED > 90" | bc -l) )); then
        ALERT="${ALERT}WARNING: Memory at ${MEM_USED}%. "
    fi
    
    # Locked queries
    if [ "$LOCKED_QUERIES" -gt 5 ]; then
        ALERT="${ALERT}WARNING: $LOCKED_QUERIES queries waiting for locks. "
    fi
    
    if [ ! -z "$ALERT" ]; then
        echo "[$TIMESTAMP] 🚨 $ALERT" | tee -a "$ALERT_FILE"
        echo "  🚨 ALERT: $ALERT" >> "$LOG_FILE"
        
        # Get top PHP processes
        echo "  Top PHP processes:" >> "$ALERT_FILE"
        ps aux | grep php | grep -v grep | head -10 >> "$ALERT_FILE"
        
        # Get long-running MySQL queries
        echo "  Long MySQL queries:" >> "$ALERT_FILE"
        mysql -u root -e "SELECT ID, USER, TIME, STATE, LEFT(INFO, 100) FROM information_schema.processlist WHERE COMMAND != 'Sleep' ORDER BY TIME DESC LIMIT 5" 2>/dev/null >> "$ALERT_FILE"
        echo "---" >> "$ALERT_FILE"
    fi
    
    echo "---" >> "$LOG_FILE"
    
    # Sleep 5 seconds
    sleep 5
done
