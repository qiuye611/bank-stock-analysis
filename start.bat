@echo off
cd /d "%~dp0"
set "PHP_EXE="
where php >nul 2>nul && set "PHP_EXE=php"
if not defined PHP_EXE (
  for /d %%D in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.NTS.8.3*") do set "PHP_EXE=%%D\php.exe"
)
if not defined PHP_EXE (
  echo 未找到 php。请先安装 PHP 8.3+ 并加入 PATH。
  pause
  exit /b 1
)
"%PHP_EXE%" -S 127.0.0.1:8787 -t public
