#!/usr/bin/env bash
# Start real nginx + Apache (event MPM + mod_proxy_fcgi) + PHP-FPM serving ONE WordPress dir, each on its own port/pool.
# usage: servers.sh <wp_dir> <work_dir> start|stop      nginx -> :8090   apache -> :8091
set -e
WP=$1; W=$2; ACT=${3:-start}; mkdir -p $W/{log,run,nginx,apache}
if [ "$ACT" = stop ]; then for p in nginx apache fpm; do [ -f $W/run/$p.pid ] && kill $(cat $W/run/$p.pid) 2>/dev/null || true; done; exit 0; fi
cat > $W/fpm.conf <<CONF
[global]
pid = $W/run/fpm.pid
error_log = $W/log/fpm.log
daemonize = yes
[nginx]
listen = $W/run/fpm-nginx.sock
user = root
group = root
pm = static
pm.max_children = 4
env[WP_URL] = http://127.0.0.1:8090
php_admin_value[memory_limit] = 512M
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $W/log/php.log
[apache]
listen = $W/run/fpm-apache.sock
user = root
group = root
pm = static
pm.max_children = 4
env[WP_URL] = http://127.0.0.1:8091
php_admin_value[memory_limit] = 512M
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $W/log/php.log
CONF
php-fpm8.3 -R -y $W/fpm.conf
cat > $W/nginx.conf <<CONF
user root; pid $W/run/nginx.pid; error_log $W/log/nginx-error.log; daemon on;
events { worker_connections 64; }
http {
  access_log $W/log/nginx-access.log; client_max_body_size 64m;
  client_body_temp_path $W/nginx/body; proxy_temp_path $W/nginx/p; fastcgi_temp_path $W/nginx/f; uwsgi_temp_path $W/nginx/u; scgi_temp_path $W/nginx/s;
  include /etc/nginx/mime.types;
  server {
    listen 127.0.0.1:8090; root $WP; index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$args; }
    location ~ \.php\$ { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass unix:$W/run/fpm-nginx.sock; fastcgi_read_timeout 600; }
  }
}
CONF
nginx -c $W/nginx.conf
cat > $W/apache.conf <<CONF
ServerRoot /etc/apache2
PidFile $W/run/apache.pid
ErrorLog $W/log/apache-error.log
Listen 127.0.0.1:8091
LoadModule mpm_event_module /usr/lib/apache2/modules/mod_mpm_event.so
LoadModule authz_core_module /usr/lib/apache2/modules/mod_authz_core.so
LoadModule access_compat_module /usr/lib/apache2/modules/mod_access_compat.so
LoadModule authz_host_module /usr/lib/apache2/modules/mod_authz_host.so
LoadModule dir_module /usr/lib/apache2/modules/mod_dir.so
LoadModule mime_module /usr/lib/apache2/modules/mod_mime.so
LoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so
LoadModule alias_module /usr/lib/apache2/modules/mod_alias.so
LoadModule proxy_module /usr/lib/apache2/modules/mod_proxy.so
LoadModule proxy_fcgi_module /usr/lib/apache2/modules/mod_proxy_fcgi.so
LoadModule autoindex_module /usr/lib/apache2/modules/mod_autoindex.so
LoadModule headers_module /usr/lib/apache2/modules/mod_headers.so
LoadModule setenvif_module /usr/lib/apache2/modules/mod_setenvif.so
TypesConfig /etc/mime.types
DocumentRoot $WP
DirectoryIndex index.php index.html
<Directory $WP>
  Options FollowSymLinks
  AllowOverride All
  Require all granted
</Directory>
<FilesMatch "\.php\$">
  SetHandler "proxy:unix:$W/run/fpm-apache.sock|fcgi://localhost"
</FilesMatch>
ProxyFCGIBackendType GENERIC
CONF
apache2 -f $W/apache.conf
sleep 1; curl -s -o /dev/null -w "nginx %{http_code}\n" http://127.0.0.1:8090/ ; curl -s -o /dev/null -w "apache %{http_code}\n" http://127.0.0.1:8091/
