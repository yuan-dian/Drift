name: {{APP_NAME}}
version: {{VERSION}}

resource:
  version-info:
    internal-name: {{APP_NAME}}
    original-filename: {{APP_NAME}}.exe
    file-version: {{VERSION}}
    product-version: {{VERSION}}
    file-description: {{APP_NAME}}

info:
  Author: {{APP_NAME}}
  Description: Drift 应用 {{APP_NAME}}

include: vendor/yuan-dian/drift/build/base.yml

sources:
  - main.php
  - src
  - bin
  - vendor/yuan-dian/drift/src
  - vendor/yuan-dian/drift/cpp-src/core
  - vendor/yuan-dian/drift/cpp-src/skia
  - path: vendor/yuan-dian/drift/cpp-src/win32
    if: PHP_OS_FAMILY == 'Windows'
  - path: vendor/yuan-dian/drift/cpp-src/x11
    if: PHP_OS_FAMILY == 'Linux'
  - path: vendor/yuan-dian/drift/cpp-src/macos
    if: PHP_OS_FAMILY == 'Darwin'
