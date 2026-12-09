@echo off
setlocal
cd /d "%~dp0"

set "PHP_BIN=C:\xampp\php\php.exe"
if not exist "%PHP_BIN%" set "PHP_BIN=php"

"%PHP_BIN%" -S 127.0.0.1:47832 integration_server.php
pause
