# Deployment templates

These files are examples, not drop-in universal configuration. Replace the
domain, project path, PHP-FPM socket, certificate paths, and log path.

## Nginx

1. Add `nginx-http.conf.example` inside nginx's `http {}` context.
2. Copy and customize `nginx-site.conf.example` as the enabled virtual host.
3. Leave `TRUSTED_PROXY_IPS` blank for this direct FastCGI example; nginx sets
   the PHP HTTPS flag and preserves the real client address.
4. Run `nginx -t` before reloading.

## Apache

Enable `headers`, `rewrite`, `ssl`, `proxy`, and `proxy_fcgi`, then customize
`apache-vhost.conf.example`. It deliberately enables this project's `.htaccess`.
Run `apachectl configtest` before reloading.

## PHP-FPM and maintenance

Merge the production INI values into the active FPM configuration, then restart
PHP-FPM. With OPcache timestamp validation disabled, every release requires an
FPM reload. Install the cleanup schedule from `cron.example` and ensure its log
is covered by log rotation.
