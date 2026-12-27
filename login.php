<?php
require_once __DIR__ . '/core/functions.php';

redirect(base_url(is_android_app_request() ? 'adm.php' : 'auth.php'));
