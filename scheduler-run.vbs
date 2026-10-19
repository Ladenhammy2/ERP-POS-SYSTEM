' Runs the Laravel scheduler hidden (no console window flash).
' Invoked every minute by Windows Task Scheduler task "LaravelScheduler-Pay".
Set sh = CreateObject("WScript.Shell")
sh.CurrentDirectory = "C:\xampp\htdocs\pay"
sh.Run "cmd /c C:\xampp\php\php.exe artisan schedule:run >> C:\xampp\htdocs\pay\storage\logs\scheduler.log 2>&1", 0, True
