---
paths:
  - ".github/**"
  - "package.json"
  - "src/**"
  - "{.distignore,.gitattributes,.gitignore}"
---

# Build and release

- `build/` is gitignored on `main`. On each push to `main`, the release workflow runs `npm run build` and force-includes `build/` on the `release` branch, which tags are cut from, so `composer require` gets the compiled editor script. The editor needs `build/editor.asset.php` at runtime.
