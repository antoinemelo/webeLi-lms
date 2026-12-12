<?php
declare(strict_types=1);

function app_start_session(): void
{
    if(session_status()===PHP_SESSION_ACTIVE)return;
    $https=(!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off')
        ||parse_url((string)(getenv('APP_PUBLIC_URL')?:getenv('APP_MAIL_BASE_URL')),PHP_URL_SCHEME)==='https';
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0');
    session_set_cookie_params(['httponly'=>true,'secure'=>$https||((bool)ini_get('session.cookie_secure')),'samesite'=>'Lax']);
    session_start();
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store, private');
}

/** Finish the response before fallback jobs, including on hosts without PHP-FPM. */
function app_finish_response(): void
{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(function_exists('fastcgi_finish_request')){fastcgi_finish_request();return;}
    if(!ob_get_level())return;
    // Do not advertise an uncompressed length if a PHP compression handler is active.
    $compressed=(bool)ini_get('zlib.output_compression')||preg_match('/gz|zlib/i',implode(' ',ob_list_handlers()));
    if(!headers_sent()&&!$compressed){
        $length=0;foreach(ob_get_status(true) as $buffer)$length+=(int)$buffer['buffer_used'];
        if(!in_array(http_response_code(),[204,304],true))header('Content-Length: '.$length);
        header('Connection: close');
    }
    ignore_user_abort(true);
    while(ob_get_level()){if(!@ob_end_flush())break;}
    flush();
}
