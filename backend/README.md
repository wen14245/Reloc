# Reloc PHP 8 backend

Copy `config.example.php` to `config.php`, set the MySQL credentials, import `schema.sql`, and serve `public/` behind HTTPS with PHP 8.0 and Nginx using `nginx-reloc.conf.example`. Create the sole administrator once with `RELOC_ADMIN_EMAIL` and `RELOC_ADMIN_PASSWORD` set, then run `php bin/create-admin.php`; the password must be at least 14 characters. The app registration flow creates active users immediately after CAPTCHA validation; no SMS or admin approval is used.

`public/index.php` is intentionally API-only. The admin UI is `public/admin.html` and uses the administrator bearer session. Keep `config.php` outside the public web root in production.
