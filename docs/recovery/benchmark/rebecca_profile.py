"""Rebecca Faoxima pool settings for a disposable unprivileged CLI/FPM fixture."""

# Rebecca internal/app/externalapps/system.go and internal/app/api/external_apps_host.go.
REBECCA_REVISION = "d36787338ee967404052a1a3435e9603623286f3"
REBECCA_MOUNT = "/bot0123456789ab"
REBECCA_PROFILE = {"revision": REBECCA_REVISION, "https_session": True, "anonymous_redirect": 303}


def pool_settings(root, error_log):
    return f"""pm = ondemand
pm.max_children = 6
pm.process_idle_timeout = 15s
pm.max_requests = 500
chdir = {root}
clear_env = yes
catch_workers_output = yes
request_terminate_timeout = 120s
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_flag[allow_url_include] = off
php_admin_flag[expose_php] = off
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
php_admin_value[error_log] = {error_log}
php_admin_value[open_basedir] = {root}:/tmp
php_admin_value[session.save_path] = {root}/.sessions
php_admin_value[upload_tmp_dir] = {root}/.tmp
php_admin_value[upload_max_filesize] = 32M
php_admin_value[post_max_size] = 32M
php_admin_value[memory_limit] = 256M
"""
