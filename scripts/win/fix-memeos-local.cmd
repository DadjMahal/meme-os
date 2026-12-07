@echo off
rem MEME OS: прописати memeos.local у Windows hosts (потрібні права адміністратора).
rem Двічі клікніть цей файл і підтвердьте запит UAC.
rem Скрипт чіпає лише записи про memeos.local — чужі домени (selfdev.local,
rem muster.local, ...) у тих самих рядках зберігаються.
powershell -NoProfile -Command "Start-Process powershell -Verb RunAs -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-NoExit','-File','%~dp0local-hosts.ps1'"
echo.
echo Якщо вікно UAC підтверджено — перевірка вже виконана в окремому вікні.
pause
