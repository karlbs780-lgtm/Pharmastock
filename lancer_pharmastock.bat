@echo off
chcp 65001 >nul
title Lancement de PharmaStock
if exist "%~dp0PharmaStock.exe" (
    start "" "%~dp0PharmaStock.exe"
    exit /b 0
)

set "PHP_BIN=C:\xampp\php\php.exe"
set "MYSQLD_BIN=C:\xampp\mysql\bin\mysqld.exe"
set "MYSQL_INI=C:\xampp\mysql\bin\my.ini"

if not exist "%PHP_BIN%" set "PHP_BIN=php"

tasklist /FI "IMAGENAME eq mysqld.exe" 2>NUL | find /I /N "mysqld.exe">NUL
if not "%ERRORLEVEL%"=="0" (
    if exist "%MYSQLD_BIN%" (
        start "" /B "%MYSQLD_BIN%" --defaults-file="%MYSQL_INI%"
        timeout /t 3 /nobreak >nul
    )
)

start "" "http://127.0.0.1:8080/login.php"
"%PHP_BIN%" -S 127.0.0.1:8080 -t "%~dp0" "%~dp0router.php"
