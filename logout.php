<?php
require_once __DIR__.'/backend/helpers.php';require_once __DIR__.'/backend/csrf.php';
header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD']==='POST'){
 verifyCsrf();$_SESSION=[];
 if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);}
 session_destroy();redirectTo('login.html');
}
?><!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sign out</title><link rel="stylesheet" href="css/style.css?v=panel1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body><main class="page-wrap narrow"><section class="panel"><h1>Sign out?</h1><form method="post"><?=csrfInput()?><div class="button-row"><button class="btn primary">Yes, sign out</button><a class="btn ghost" href="<?=h(roleRedirect((string)($_SESSION['role']??'user')))?>">Cancel</a></div></form></section></main></body></html>
