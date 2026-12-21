<?php
declare(strict_types=1);

// Proteção das rotas com API_AUTH_MODE=required. Só cenários recusados antes de qualquer acesso ao banco.
$cases = [
    // [método, uri, Authorization, status esperado]
    ['POST', '/fiscal/emissoes', null, 401],
    ['POST', '/fiscal/nfe', null, 401],
    ['POST', '/company/list', null, 401],
    ['POST', '/company/list', 'Basic abc', 401],
    ['GET', '/auth/me', null, 401],
    ['GET', '/api-keys', null, 401],
    ['GET', '/webhooks', null, 401],
    ['GET', '/panel/emissions', null, 401],
    // Chave de API (nova ou antiga) não abre rotas do painel (só sessão).
    ['GET', '/api-keys', 'Bearer ms_key_' . str_repeat('k', 40), 401],
    ['GET', '/panel/emissions', 'Bearer ms_key_' . str_repeat('k', 40), 401],
    ['GET', '/webhooks', 'Bearer ms_test_' . str_repeat('a', 40), 401],
    ['GET', '/account', 'Bearer ms_live_' . str_repeat('b', 40), 401],
    ['GET', '/account/billing', null, 401],
    ['GET', '/account/billing', 'Bearer ms_live_' . str_repeat('c', 40), 401],
    // Admin: sem ADMIN_API_TOKEN configurado, nada entra.
    ['GET', '/admin/accounts', null, 401],
    ['PUT', '/admin/accounts/1/billing', 'Bearer qualquer-coisa', 401],
    ['GET', '/admin/plans', 'Bearer ms_test_' . str_repeat('d', 40), 401],
    ['GET', '/', null, 200],
];
foreach ($cases as [$method, $uri, $authorization, $expected]) {
    $code = 'require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).';'
        .'$_ENV["API_AUTH_MODE"]="required";putenv("API_AUTH_MODE=required");'
        .'$_ENV["ADMIN_API_TOKEN"]="";putenv("ADMIN_API_TOKEN=");'
        .'$_SERVER["REQUEST_METHOD"]='.var_export($method,true).';'
        .'$_SERVER["REQUEST_URI"]='.var_export($uri,true).';'
        .'$_SERVER["SCRIPT_NAME"]="/index.php";'
        .($authorization === null ? '' : '$_SERVER["HTTP_AUTHORIZATION"]='.var_export($authorization,true).';')
        .'http_response_code(200);register_shutdown_function(function(){echo "\nSTATUS=".http_response_code();});'
        .'try{App\\Routers\\Routers::execute();}catch(App\\Http\\HttpException $e){App\\Http\\JsonResponse::error($e->getMessage(),$e->status(),$e->context());}';
    $process = proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível iniciar o teste de autenticação.');
    $output = stream_get_contents($pipes[1]);$error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);proc_close($process);
    if (!str_ends_with($output,'STATUS='.$expected)) {
        throw new RuntimeException('Autenticação falhou: '.$method.' '.$uri.' (esperado '.$expected.'). '.$output.$error);
    }
}
echo "Autenticação: ".count($cases)." cenários aprovados, sem acesso ao banco.\n";
