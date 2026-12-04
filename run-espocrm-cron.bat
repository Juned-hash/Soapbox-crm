@echo off

cd /d C:\xampp\htdocs\espocrm

"C:\xampp\php\php.exe" -f cron.php >> "C:\xampp\htdocs\espocrm\data\logs\cron-task.log" 2>&1