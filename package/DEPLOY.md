# WPASM-PHP on shared PHP hosting

WordPress, rewritten in assembly, running in PHP, because regular PHP was too fast.

This directory serves a WordPress-1.5-era blog by running the unmodified WPASM x86-64 binary
(`app/guest/wp-fcgi`) inside a pure PHP x86-64 emulator. No FFI, no extensions beyond PHP's
standard ones, no external processes.

## Requirements

- PHP 8.3 or newer, `memory_limit` >= 128M, `max_execution_time` >= 60.
- OPcache with JIT (`opcache.jit=tracing`) is optional and makes pages several times faster.
- MySQL or MariaDB reachable over TCP or a Unix socket. The WPASM database user must use
  `mysql_native_password`, because WPASM implements only that handshake.
- Apache with `.htaccess` (mod_rewrite), or any server that routes every request to `index.php`.
- `enable_post_data_reading=Off`, so multipart bodies (uploads, OPML import) reach WPASM.
  The package sets it in `.user.ini` (PHP-FPM/CGI) and `.htaccess` (mod_php); elsewhere set
  it in the PHP pool configuration. Without it, multipart requests get a 500.

## Install

1. Upload the whole directory to the root of a domain or subdomain. WPASM generates root-relative
   links, so a subdirectory install does not work.
2. Create a database and a user. Import `app/sql/seed.sql`, then `app/sql/shop-demo.sql`
   (phpMyAdmin or `mysql`).
3. Set the site URL, which WPASM's admin Referer check needs:
   `UPDATE wp_options SET option_value='https://example.com' WHERE option_name IN ('siteurl','home');`
4. Put the database credentials in `app/config.php`.
5. Open the site. The admin is at `/wp-admin/`, user `admin`, password `adminpass`. Change the
   password at once.

On nginx, route everything to `index.php` and deny `/app/`:
`location /app/ { deny all; } location / { try_files /index.php =404; ... fastcgi ... }`.

## Licence

`app/guest/wp-fcgi`, `app/guest/static` and `app/sql` come from WPASM, under GPL-2.0-or-later
(`app/guest/WPASM-LICENSE`). Source: https://github.com/cullenwebber/wpasm at the commit in
`app/guest/WPASM-COMMIT`.
