# Local PHP test runtime

This directory contains development tools only. Do not upload it with the website.

The portable PHP 8.5.11 x64 NTS package comes from the official PHP distribution:

- Source: https://downloads.php.net/~windows/releases/archives/php-8.5.11-nts-Win32-vs17-x64.zip
- SHA-256: `0ea96e0d2b9b737a6036f05cf4e95c49313faa6d0f27bd97edb2742503f0c043`
- Download instructions: https://www.php.net/downloads.php?os=windows

The archive was verified before extraction. This runtime is not installed globally and does not change `PATH`.

From the workspace root, use PowerShell:

```powershell
& '.\.tools\php-8.5.11\php.exe' -n -d error_reporting=24575 -l '.\minibridge-room-api.php'
& '.\.tools\php-8.5.11\php.exe' -n -d error_reporting=24575 '.\tests\minibridge-room.test.php'
```

`24575` enables the standard PHP errors except deprecations, so PHP 8.5's existing `$http_response_header` deprecation does not interfere with tests that load API helpers before the HTTP handler.
