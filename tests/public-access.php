<?php
declare(strict_types=1);

// Exercita o roteador real sem chamar controllers fiscais ou alterar cadastros.
$cases = [
    ['GET', '', null, '/', 200],
    ['POST', '', null, '/', 200],
    ['GET', 'fixture-configurada', 'fixture-incorreta', '/', 200],
    ['POST', 'fixture-configurada', null, '/company', 200],
    ['PUT', '', null, '/rota-inexistente', 404],
    ['GET', 'fixture-configurada', null, '/company', 200],
    ['POST', 'fixture-configurada', 'fixture-incorreta', '/', 200],
];
foreach ($cases as [$method, $configured, $provided, $uri, $expected]) {
    $code = 'require '.var_export(dirname(__DIR__).'/vendor/autoload.php',true).';'
        .'$_ENV["API_TOKEN"]='.var_export($configured,true).';'
        .'putenv('.var_export('API_TOKEN='.$configured,true).');'
        .'$_SERVER["REQUEST_METHOD"]='.var_export($method,true).';'
        .'$_SERVER["REQUEST_URI"]='.var_export($uri,true).';'
        .'$_SERVER["SCRIPT_NAME"]="/index.php";'
        .($provided === null ? '' : '$_SERVER["HTTP_AUTHORIZATION"]='.var_export('Bearer '.$provided,true).';')
        .'http_response_code(200);register_shutdown_function(function(){echo "\nSTATUS=".http_response_code();});'
        .'App\\Routers\\Routers::execute();';
    $process = proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível iniciar o teste público.');
    $output = stream_get_contents($pipes[1]);$error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit = proc_close($process);
    if ($exit !== 0 || !str_ends_with($output,'STATUS='.$expected)) {
        throw new RuntimeException('Acesso público falhou: '.$method.' '.$uri.' (esperado '.$expected.'). '.$error);
    }
}
echo "Acesso público: ".count($cases)." cenários aprovados, sem emissão ou acesso ao banco.\n";
