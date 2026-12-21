<?php

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Auth\AuthContext;
use App\Auth\Tokens;
use App\Controllers\CompanyController;
use App\Controllers\CupomFiscalController;
use App\Controllers\EmissoesEventosController;
use App\Controllers\Fiscal\CRT1Controller;
use App\Controllers\Fiscal\CRT3Controller;
use App\Controllers\FiscalController;
use App\Controllers\Fiscal\NotaServicoController;
use App\Controllers\UtilsController;
use App\Http\HttpException;
use App\Models\CompanyModel;
use App\Models\Concerns\FindsByFilters;
use App\Models\EmissoesModel;
use App\Services\Fiscal\FiscalMath;
use App\Services\Fiscal\PendingEmissionResolver;
use App\Services\Fiscal\FiscalSequence;
use App\Services\CompanyLogoStorage;

final class TestFilterModel
{
    use FindsByFilters;

    private PDO $conn;
    private string $table = 'items';

    public function __construct(PDO $connection)
    {
        $this->conn = $connection;
    }

    public function search($filters = [], $limit = null): array
    {
        return $this->findByFilters($filters, $limit);
    }

    protected function filterableColumns(): array
    {
        return ['id', 'name'];
    }
}

final class TestOrderedFilterModel
{
    use FindsByFilters;

    private PDO $conn;
    private string $table = 'items';

    public function __construct(PDO $connection)
    {
        $this->conn = $connection;
    }

    public function search($filters = [], $limit = null): array
    {
        return $this->findByFilters($filters, $limit);
    }

    protected function filterableColumns(): array
    {
        return ['id', 'name'];
    }

    protected function defaultOrderBy(): ?array
    {
        return ['id', 'DESC'];
    }
}

$tests = [];

$test = static function (string $name, callable $callback) use (&$tests): void {
    $tests[] = [$name, $callback];
};

$assertSame = static function ($expected, $actual, string $message = ''): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message ?: sprintf(
            'Expected %s, got %s',
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$assertTrue = static function ($actual, string $message = '') use ($assertSame): void {
    $assertSame(true, $actual, $message);
};

$test('normaliza documentos', static function () use ($assertSame): void {
    $assertSame('12345678000190', UtilsController::soNumero('12.345.678/0001-90'));
});

$test('normaliza PEM com quebra de linha final para comunicação SOAP', static function () use ($assertSame): void {
    $method = new ReflectionMethod(UtilsController::class, 'normalizePem');
    $method->setAccessible(true);
    $pem = "  -----BEGIN PRIVATE KEY-----\r\nABC\r\n-----END PRIVATE KEY-----  ";

    $assertSame(
        "-----BEGIN PRIVATE KEY-----\nABC\n-----END PRIVATE KEY-----\n",
        $method->invoke(null, $pem)
    );
});

$test('preserva a cadeia intermediária do PFX usado pela NFePHP', static function () use ($assertSame): void {
    $options = [
        'digest_alg' => 'sha256',
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];

    $caKey = openssl_pkey_new($options);
    $caCsr = openssl_csr_new(['commonName' => 'CA TESTE'], $caKey, $options);
    $caCertificate = openssl_csr_sign($caCsr, null, $caKey, 30, $options);
    openssl_x509_export($caCertificate, $caPem);

    $leafKey = openssl_pkey_new($options);
    $leafCsr = openssl_csr_new(['commonName' => 'EMPRESA TESTE:12345678000190'], $leafKey, $options);
    $leafCertificate = openssl_csr_sign($leafCsr, $caCertificate, $caKey, 30, $options);
    openssl_pkcs12_export(
        $leafCertificate,
        $pfx,
        $leafKey,
        'senha-teste',
        ['extracerts' => [$caPem]]
    );

    $opened = UtilsController::openCertificate($pfx, 'senha-teste');
    $assertSame(1, count($opened['extracerts']));

    $certificate = UtilsController::readPfxForNFePHP($pfx, 'senha-teste');
    $assertSame(1, count($certificate->chainKeys->listChain()));
});

$test('filtros SQL usam allowlist e parâmetros', static function () use ($assertSame): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    $pdo->exec("INSERT INTO items (name) VALUES ('normal'), ('outro')");
    $model = new TestFilterModel($pdo);

    $assertSame('normal', $model->search(['name' => 'normal'], 1)[0]['name']);
    $assertSame([], $model->search(['name' => "normal' OR 1=1 --"]));

    try {
        $model->search(['name OR 1=1' => 'x']);
        throw new RuntimeException('Filtro inválido foi aceito.');
    } catch (InvalidArgumentException $exception) {
        $assertSame(true, str_contains($exception->getMessage(), 'não permitido'));
    }

    $assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn());
});

$test('consulta ordenada aplica limite depois da ordenação', static function () use ($assertSame): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    $pdo->exec("INSERT INTO items (name) VALUES ('primeiro'), ('ultimo')");
    $model = new TestOrderedFilterModel($pdo);

    $result = $model->search([], 1);

    $assertSame(2, (int) $result[0]['id']);
    $assertSame('ultimo', $result[0]['name']);
});

$test('consulta eventos encaminha filtros e apresenta link público', static function () use ($assertSame): void {
    $_ENV['URL_BASE'] = 'https://api.example.test/';
    $receivedFilter = null;
    $receivedLimit = null;
    $controller = new EmissoesEventosController(
        static function ($filter, $limit) use (&$receivedFilter, &$receivedLimit): array {
            $receivedFilter = $filter;
            $receivedLimit = $limit;

            return [[
                'id' => 7,
                'chave' => '13260712345678000190550010000001231123456780',
                'tipo' => 'CC',
                'protocolo' => '113260000000003',
                'xml' => '<procEventoNFe/>',
                'link' => 'app/storage/fiscal/pdf/pdf_cce_chave_seq1.pdf',
            ]];
        }
    );

    set_error_handler(static fn(): bool => true, E_WARNING);
    ob_start();
    try {
        $controller->find([
            'filter' => ['chave' => '13260712345678000190550010000001231123456780', 'tipo' => 'CC'],
            'limit' => 10,
        ]);
        $response = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        ob_end_clean();
        restore_error_handler();
    }

    $assertSame(
        ['chave' => '13260712345678000190550010000001231123456780', 'tipo' => 'CC'],
        $receivedFilter
    );
    $assertSame(10, $receivedLimit);
    $assertSame(
        'https://api.example.test/app/storage/fiscal/pdf/pdf_cce_chave_seq1.pdf',
        $response[0]['link']
    );
    $assertSame('<procEventoNFe/>', $response[0]['xml']);
});

$test('CST de PIS/COFINS: tabela completa e sempre com 2 dígitos', static function () use ($assertTrue, $assertSame): void {
    $assertTrue(UtilsController::validaCST('01'));
    $assertTrue(UtilsController::validaCST(6));
    // 49 e 99 são comuns no Simples e antes eram trocados por 06.
    foreach (['49', '50', '56', '60', '67', '70', '75', '98', '99'] as $cst) {
        $assertSame($cst, UtilsController::normalizaCST($cst));
    }
    $assertSame('06', UtilsController::normalizaCST(6));
    $assertSame('06', UtilsController::normalizaCST('6'));
    foreach (['00', '10', '48', '57', '68', '76', '97', '100', 'ab', '', ' ', '6.0', null, [], true] as $cst) {
        $assertSame(null, UtilsController::normalizaCST($cst), 'CST ' . json_encode($cst) . ' deveria ser inválido.');
    }

    $errors = UtilsController::pisCofinsCstErrors(
        ['cst_pis' => '10', 'cst_cofins' => '99', 'pis' => ['cst' => 'x'], 'cofins' => ['cst' => '01'], 'pis_cst' => null],
        'produtos[0]'
    );
    $assertSame(2, count($errors));
    $assertTrue(str_contains($errors[0], 'produtos[0].cst_pis: CST de PIS 10 inválido'));
    $assertTrue(str_contains($errors[1], 'produtos[0].pis.cst: CST de PIS x inválido'));
    $assertSame([], UtilsController::pisCofinsCstErrors(['cst_pis' => 6, 'cofins' => 'texto'], 'p'));
    // Vazio é tratado como não informado (compatível com clientes que mandam "").
    $assertSame([], UtilsController::pisCofinsCstErrors(['cst_pis' => '', 'cst_cofins' => ' ', 'pis' => ['cst' => '']], 'p'));
});

$test('valida CSOSN', static function () use ($assertTrue, $assertSame): void {
    $assertTrue(UtilsController::validaCSOSN('102'));
    $assertSame(false, UtilsController::validaCSOSN('999'));
});

$test('resolve tipo de operação pelo CFOP', static function () use ($assertSame): void {
    $assertSame(0, UtilsController::verificarOperacaoPorCFOP('1102'));
    $assertSame(1, UtilsController::verificarOperacaoPorCFOP('5102'));
});

$test('monta URL pública sem barras duplicadas', static function () use ($assertSame): void {
    $_ENV['URL_BASE'] = 'https://api.example.test/';
    $assertSame(
        'https://api.example.test/app/storage/file.pdf',
        UtilsController::publicUrl('/app/storage/file.pdf')
    );
});

$test('gera identificador DPS determinístico', static function () use ($assertSame): void {
    $controller = (new ReflectionClass(NotaServicoController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(NotaServicoController::class, 'gerarIdDPS');
    $method->setAccessible(true);
    $id = $method->invoke($controller, '1302603', '12345678000190', 1, 15);

    $assertSame('DPS130260311234567800019000001000000000000015', $id);
});

$test('rateia frete em centavos sem perder nem sobrar', static function () use ($assertSame): void {
    $assertSame(['a' => 3.34, 'b' => 3.33, 'c' => 3.33], FiscalMath::allocate(10, ['a' => 1, 'b' => 1, 'c' => 1]));
    $assertSame([0 => 5.0, 1 => 5.0], FiscalMath::allocate(10, [50, 50]));
    $assertSame([0 => 0.0, 1 => 0.0], FiscalMath::allocate(0, [50, 50]));
    $assertSame(10.0, array_sum(FiscalMath::allocate(10, [1, 2, 3, 4, 5, 6, 7])));
    $assertSame(1.11, FiscalMath::itemTotal('3', '0.37'));
    $assertSame(0.29, FiscalMath::itemTotal(0.1, 2.85));
});

$test('total IBS não inclui produto nem CBS', static function () use ($assertSame): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    foreach ([
        'baseCalculo' => 100.0,
        'aliquotaIbsEstadual' => 1.0,
        'aliquotaIbsMunicipal' => 2.0,
        'aliquotaCbs' => 3.0,
    ] as $propertyName => $value) {
        $property = new ReflectionProperty(CRT1Controller::class, $propertyName);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }

    $method = new ReflectionMethod(CRT1Controller::class, 'generateIBSCBSData');
    $method->setAccessible(true);
    $method->invoke($controller, ['total' => 100], 1);

    $totalIbs = new ReflectionProperty(CRT1Controller::class, 'totalIBS');
    $totalIbs->setAccessible(true);
    $assertSame(3.0, $totalIbs->getValue($controller));
});

$test('combustível exige tributação explícita', static function () use ($assertSame): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(CRT1Controller::class, 'addICMSCombTag');
    $method->setAccessible(true);

    try {
        $method->invoke($controller, ['origem' => 0], 0);
        throw new RuntimeException('A validação de combustível não foi executada.');
    } catch (ReflectionException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        $cause = $exception instanceof ReflectionException ? $exception : $exception->getPrevious();
        $message = $cause?->getMessage() ?? $exception->getMessage();
        $assertSame(true, str_contains($message, 'icms_combustivel'));
    }

    $result = $method->invoke($controller, [
        'origem' => 0,
        'icms_combustivel' => [
            'CST' => '61',
            'qBCMonoRet' => '10.0000',
            'adRemICMSRet' => '1.2200',
            'vICMSMonoRet' => '12.20',
        ],
    ], 0);
    $assertSame('12.20', $result->vICMSMonoRet);
});

$test('não expõe segredos da empresa', static function () use ($assertSame): void {
    $controller = new CompanyController();
    $method = new ReflectionMethod(CompanyController::class, 'sanitizeCompany');
    $method->setAccessible(true);
    $result = $method->invoke($controller, [
        'id' => 1,
        'cnpj' => '12345678000190',
        'senha' => 'secret',
        'certificado' => 'certificate.pfx',
        'csc' => 'secret-csc',
        'csc_id' => '1',
        'csc_homologacao' => 'secret-csc-test',
        'csc_id_homologacao' => '2',
    ]);

    $assertSame(['id' => 1, 'cnpj' => '12345678000190'], $result);
});

$test('valida, salva e remove logo da empresa', static function () use ($assertSame, $assertTrue): void {
    $directory = sys_get_temp_dir() . '/emissor-logo-' . bin2hex(random_bytes(8));
    $storage = new CompanyLogoStorage($directory);
    $fileName = null;

    try {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $fileName = $storage->store('data:image/png;base64,' . $png);

        $assertTrue(str_starts_with($fileName, 'logo_'));
        $assertTrue(str_ends_with($fileName, '.png'));
        $assertTrue(is_file($directory . '/' . $fileName));

        try {
            $storage->store('data:image/jpeg;base64,' . $png);
            throw new RuntimeException('Data URL com MIME divergente foi aceita.');
        } catch (InvalidArgumentException $exception) {
            $assertTrue(str_contains($exception->getMessage(), 'não corresponde'));
        }

        try {
            $storage->store(base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>'));
            throw new RuntimeException('SVG foi aceito como logo.');
        } catch (InvalidArgumentException $exception) {
            $assertTrue(str_contains($exception->getMessage(), 'Formato'));
        }
    } finally {
        $storage->remove($fileName);
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

$test('apresenta URL pública da logo sem expor nome interno', static function () use ($assertSame): void {
    $_ENV['URL_BASE'] = 'https://api.example.test/';
    $controller = new CompanyController();
    $method = new ReflectionMethod(CompanyController::class, 'presentCompany');
    $method->setAccessible(true);
    $result = $method->invoke($controller, [
        'id' => 1,
        'logo' => 'logo_example.png',
        'senha' => 'secret',
        'dados_certificado' => [
            'subject' => ['CN' => 'EMPRESA TESTE:12345678000190'],
            'validFrom_time_t' => 1767225600,
            'validTo_time_t' => 1798761600,
        ],
    ]);

    $assertSame([
        'id' => 1,
        'dados_certificado' => [
            'titular' => 'EMPRESA TESTE:12345678000190',
            'valido_de' => date(DATE_ATOM, 1767225600),
            'valido_ate' => date(DATE_ATOM, 1798761600),
        ],
        'logo_url' => 'https://api.example.test/app/storage/logos/logo_example.png',
    ], $result);
});

$test('validação da NF-e retorna todos os campos inválidos em error_tags', static function () use ($assertSame, $assertTrue): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(CRT1Controller::class, 'validateEmissionData');
    $method->setAccessible(true);

    try {
        $method->invoke($controller, [
            'cnpj' => '123',
            'cfop' => '51',
            'cliente' => 'inválido',
            'produtos' => [['quantidade' => 0, 'valor' => -1]],
            'total' => 'inválido',
            'pagamentos' => [['valorpago' => -1]],
        ]);
        throw new RuntimeException('Payload inválido foi aceito.');
    } catch (HttpException $exception) {
        $assertSame(422, $exception->status());
        $tags = $exception->context()['error_tags'] ?? [];
        $assertTrue(count($tags) > 5, 'A validação deveria acumular os erros do payload.');
        $assertTrue((bool) array_filter($tags, static fn($tag) => str_contains($tag, 'cliente: deve ser um objeto')));
        $assertTrue((bool) array_filter($tags, static fn($tag) => str_contains($tag, 'pagamentos[0].codigo')));
    }
});

$test('retorno de conserto monta ide, referência e pagamento 90 sem troco', static function () use ($assertSame, $assertTrue): void {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function configure(array $data, array $payments): void
        {
            $this->data = $data;
            $this->pagamentos = $payments;
            $this->serie = 1;
            $this->numero = 123;
            $this->dataEmissao = '2026-07-31T12:00:00-04:00';
            $this->modo_emissao = 1;
            $this->currentChave = '29260701272713000177550010000001231234567890';
            $this->company = new class {
                public function getCodigo_uf(): string { return '29'; }
                public function getCodigo_municipio(): string { return '2903201'; }
                public function getUf(): string { return 'BA'; }
            };
        }

        public function validateContract(array $data): void
        {
            $this->validateEmissionData($data);
        }

        public function ide(array $data): object
        {
            return $this->generateIdeData($data);
        }

        public function references(array $data): array
        {
            return $this->referencedNfeKeys($data);
        }

        public function reference(string $key): object
        {
            return $this->generateReferencia($key);
        }

        public function payment(array $payment): object
        {
            return $this->generatePagamentoData($payment);
        }

        public function paymentGroup(): object
        {
            return $this->generateFaturaData();
        }
    };

    $key = '29260510962697000720550020000500781262109988';
    $formattedKey = '2926 0510 9626 9700 0720 5500 2000 0500 7812 6210 9988';
    $payload = [
        'cnpj' => '01272713000177',
        'cfop' => '5916',
        'operacao' => 'Retorno de mercadoria ou bem recebido para conserto ou reparo',
        'finalidade' => 1,
        'indicador_presenca' => 0,
        'consumidor_final' => 'S',
        'nota_referencia' => $formattedKey,
        'notas_referenciadas' => [$key, $formattedKey],
        'cliente' => [
            'nome' => 'AMAGGI LOUIS DREYFUS ZEN NOH GRAOS S.A',
            'tipo_documento' => 'CNPJ',
            'documento' => '10962697000720',
            'endereco' => [
                'logradouro' => 'RODOVIA BA 225 KM 69 COACERAL',
                'numero' => 'S/N',
                'bairro' => 'ZONA RURAL',
                'codigo_municipio' => '2911105',
                'municipio' => 'Formosa do Rio Preto',
                'uf' => 'BA',
                'cep' => '47990000',
            ],
        ],
        'produtos' => [[
            'codigo' => '98',
            'ean' => null,
            'descricao' => 'PA CARREGADEIRA CASE W20E',
            'ncm' => '84295199',
            'cfop' => '5916',
            'unidade' => 'UN',
            'quantidade' => 1,
            'valor' => 298000,
            'total' => 298000,
            'origem' => 0,
        ]],
        'total' => 298000,
        'total_pago' => 0,
        'troco' => 0,
        'pagamentos' => [['codigo' => '90', 'valorpago' => 0]],
    ];

    $controller->validateContract($payload);
    $controller->configure($payload, [['indPag' => 2, 'tPag' => '90', 'valorpago' => 0]]);

    $ide = $controller->ide($payload);
    $references = $controller->references($payload);
    $payment = $controller->payment(['indPag' => 2, 'tPag' => '90', 'valorpago' => 0]);
    $paymentGroup = $controller->paymentGroup();

    $assertSame(1, $ide->finNFe);
    $assertSame(0, $ide->indPres);
    $assertSame([$key], $references);
    $assertSame('90', $payment->tPag);
    $assertSame('0.00', $payment->vPag);
    $assertSame(false, property_exists($payment, 'indPag'));
    $assertSame(false, property_exists($paymentGroup, 'vTroco'));

    $make = new \NFePHP\NFe\Make(10);
    $info = new stdClass();
    $info->versao = '4.00';
    $make->taginfNFe($info);
    $ideNode = $make->tagide($ide);
    $referenceNode = $make->tagrefNFe($controller->reference($references[0]));
    $make->tagpag($paymentGroup);
    $paymentNode = $make->tagdetPag($payment);

    $nodeXml = static fn(\DOMNode $node): string => (string) $node->ownerDocument->saveXML($node);
    $ideXml = $nodeXml($ideNode);
    $referenceXml = $nodeXml($referenceNode);
    $paymentXml = $nodeXml($paymentNode);

    $assertTrue(str_contains($ideXml, '<finNFe>1</finNFe>'), 'Fragmento ide não contém finNFe=1.');
    $assertTrue(str_contains($ideXml, '<indPres>0</indPres>'), 'Fragmento ide não contém indPres=0.');
    $assertTrue(
        str_contains($referenceXml, '<refNFe>' . $key . '</refNFe>'),
        'Fragmento NFref não contém a chave normalizada.'
    );
    $assertTrue(str_contains($paymentXml, '<tPag>90</tPag>'), 'Fragmento detPag não contém tPag=90.');
    $assertTrue(str_contains($paymentXml, '<vPag>0.00</vPag>'), 'Fragmento detPag não contém vPag=0.00.');
    $assertSame(false, str_contains($paymentXml, '<indPag>'), 'Fragmento detPag contém indPag indevido.');
});

$test('retorno de conserto rejeita referência, presença e pagamento 90 inválidos', static function () use ($assertSame, $assertTrue): void {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function validateContract(array $data): void
        {
            $this->validateEmissionData($data);
        }
    };

    $payload = [
        'cnpj' => '01272713000177',
        'cfop' => '5916',
        'finalidade' => 1,
        'indicador_presenca' => 8,
        'nota_referencia' => '123',
        'cliente' => [
            'nome' => 'CLIENTE TESTE',
            'tipo_documento' => 'CNPJ',
            'documento' => '10962697000720',
            'endereco' => [
                'logradouro' => 'RUA TESTE', 'numero' => '1', 'bairro' => 'CENTRO',
                'codigo_municipio' => '2911105', 'municipio' => 'Formosa do Rio Preto',
                'uf' => 'BA', 'cep' => '47990000',
            ],
        ],
        'produtos' => [[
            'codigo' => '98', 'ean' => null, 'descricao' => 'PRODUTO TESTE', 'ncm' => '84295199',
            'cfop' => '5916', 'unidade' => 'UN', 'quantidade' => 1, 'valor' => 100, 'total' => 100, 'origem' => 0,
        ]],
        'total' => 100,
        'total_pago' => 100,
        'troco' => 10,
        'pagamentos' => [
            ['codigo' => '90', 'valorpago' => 10],
            ['codigo' => '01', 'valorpago' => 90],
        ],
    ];

    try {
        $controller->validateContract($payload);
        throw new RuntimeException('Contrato fiscal inválido foi aceito.');
    } catch (HttpException $exception) {
        $assertSame(422, $exception->status());
        $tags = $exception->context()['error_tags'] ?? [];
        $joined = implode(' ', $tags);
        $assertTrue(str_contains($joined, 'indicador_presenca'));
        $assertTrue(str_contains($joined, 'nota_referencia'));
        $assertTrue(str_contains($joined, 'deve ser informada sozinha'));
        $assertTrue(str_contains($joined, 'valor pago igual a zero'));
        $assertTrue(str_contains($joined, 'troco'));
    }
});

$test('obrigatoriedade de referência depende da finalidade, não do CFOP de retorno de conserto', static function () use ($assertSame, $assertTrue): void {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function validateContract(array $data): void
        {
            $this->validateEmissionData($data);
        }

        public function references(array $data): array
        {
            return $this->referencedNfeKeys($data);
        }
    };

    $base = [
        'cnpj' => '01272713000177',
        'cfop' => '6916',
        'finalidade' => 1,
        'indicador_presenca' => 0,
        'cliente' => [
            'nome' => 'CLIENTE TESTE',
            'tipo_documento' => 'CNPJ',
            'documento' => '10962697000720',
            'endereco' => [
                'logradouro' => 'RUA TESTE', 'numero' => '1', 'bairro' => 'CENTRO',
                'codigo_municipio' => '2611606', 'municipio' => 'Recife',
                'uf' => 'PE', 'cep' => '50000000',
            ],
        ],
        'produtos' => [[
            'codigo' => '98', 'ean' => null, 'descricao' => 'PRODUTO TESTE', 'ncm' => '84295199',
            'cfop' => '6916', 'unidade' => 'UN', 'quantidade' => 1, 'valor' => 100, 'total' => 100, 'origem' => 0,
        ]],
        'total' => 100,
        'total_pago' => 0,
        'troco' => 0,
        'pagamentos' => [['codigo' => '90', 'valorpago' => 0]],
    ];

    $rejectionTags = static function (array $payload) use ($controller, $assertSame): array {
        try {
            $controller->validateContract($payload);
        } catch (HttpException $exception) {
            $assertSame(422, $exception->status());
            return $exception->context()['error_tags'] ?? [];
        }
        return [];
    };

    // Retorno de conserto com finalidade normal e sem chave: aceito, sem NFref.
    foreach ([[], ['nota_referencia' => ''], ['nota_referencia' => null, 'notas_referenciadas' => []]] as $variant) {
        $payload = array_merge($base, $variant);
        $assertSame([], $rejectionTags($payload), 'Retorno de conserto sem chave foi rejeitado.');
        $assertSame([], $controller->references($payload));
    }

    // Chave válida continua aceita e normalizada.
    $key = '29260510962697000720550020000500781262109988';
    $payload = array_merge($base, ['nota_referencia' => '2926 0510 9626 9700 0720 5500 2000 0500 7812 6210 9988']);
    $assertSame([], $rejectionTags($payload));
    $assertSame([$key], $controller->references($payload));

    // Chave informada com tamanho inválido continua rejeitada, sem mensagem duplicada de obrigatoriedade.
    $tags = $rejectionTags(array_merge($base, ['notas_referenciadas' => ['1234']]));
    $assertSame(['notas_referenciadas[0]: informe uma chave de NF-e com 44 dígitos.'], $tags);

    // Devolução (finalidade 4) e complementar (finalidade 2) continuam exigindo referência.
    foreach ([4 => 'finalidade 4', 2 => 'finalidade 2'] as $finalidade => $criterio) {
        $tags = $rejectionTags(array_merge($base, ['finalidade' => $finalidade]));
        $joined = implode(' ', $tags);
        $assertTrue(str_contains($joined, 'nota_referencia'), "Finalidade {$finalidade} sem chave foi aceita.");
        $assertTrue(str_contains($joined, $criterio), 'Mensagem não explica o critério aplicado.');

        $assertSame([], $rejectionTags(array_merge($base, ['finalidade' => $finalidade, 'nota_referencia' => $key])));
    }
});

$test('validação fiscal explica CFOP interestadual e CSOSN incompatível', static function () use ($assertSame, $assertTrue): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    $company = new class {
        public function getUf(): string
        {
            return 'AM';
        }

        public function getCrt(): int
        {
            return 1;
        }
    };
    $property = new ReflectionProperty(CRT1Controller::class, 'company');
    $property->setAccessible(true);
    $property->setValue($controller, $company);

    $method = new ReflectionMethod(CRT1Controller::class, 'validateEmissionContext');
    $method->setAccessible(true);

    try {
        $method->invoke($controller, [
            'cfop' => '5102',
            'cliente' => ['endereco' => ['uf' => 'RJ']],
            'produtos' => [['cfop' => '5102', 'cst_icms' => '00']],
        ]);
        throw new RuntimeException('Dados fiscais incompatíveis foram aceitos.');
    } catch (HttpException $exception) {
        $assertSame(422, $exception->status());
        $tags = $exception->context()['error_tags'] ?? [];
        $assertTrue((bool) array_filter($tags, static fn($tag) => str_contains($tag, 'Use um CFOP iniciado por 6')));
        $assertTrue((bool) array_filter($tags, static fn($tag) => str_contains($tag, 'CSOSN 00 inválido')));
    }
});

$test('falha de emissão sempre produz error_tags sem expor segredo', static function () use ($assertTrue): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(CRT1Controller::class, 'emissionErrorTags');
    $method->setAccessible(true);
    $tags = $method->invoke(
        $controller,
        new RuntimeException('SQLSTATE conexão recusada password=segredo'),
        'inicialização'
    );

    $assertTrue($tags !== []);
    $assertTrue(!str_contains(implode(' ', $tags), 'segredo'));
});

$test('erro TLS da NFC-e explica recusa do certificado pela SEFAZ', static function () use ($assertSame, $assertTrue): void {
    $controller = (new ReflectionClass(CupomFiscalController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(CupomFiscalController::class, 'emissionErrorTags');
    $method->setAccessible(true);
    $tags = $method->invoke(
        $controller,
        new RuntimeException('SSL routines: ssl3_read_bytes: sslv3 alert certificate unknown'),
        'comunicação com a SEFAZ'
    );

    $joined = implode(' ', $tags);
    $assertTrue($tags !== []);
    $assertTrue(str_contains($joined, 'SEFAZ recusou o certificado'));
    $assertSame(false, str_contains($joined, 'sslv3'));
});

$test('rejeição da SEFAZ não é duplicada em error_tags', static function () use ($assertSame): void {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function analyze(object $response): void
        {
            $this->analisaRetorno($response);
        }
    };

    // A suíte já escreveu resultados no STDOUT quando este teste roda; em CLI,
    // isso faria header() emitir um warning antes do JSON capturado.
    set_error_handler(static fn(): bool => true, E_WARNING);
    ob_start();
    try {
        $controller->analyze((object) [
            'cStat' => 204,
            'xMotivo' => 'Rejeição: Duplicidade de NF-e [nRec: 310000133336764]',
        ]);
        $response = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        ob_end_clean();
        restore_error_handler();
    }

    $assertSame(204, $response['codigo']);
    $assertSame('Rejeição: Duplicidade de NF-e [nRec: 310000133336764]', $response['error']);
    $assertSame([], $response['error_tags']);
});

$test('lote síncrono com uma NF-e encaminha infProt com cStat', static function () use ($assertSame): void {
    $controller = new class extends CRT1Controller {
        public array $received = [];

        public function __construct()
        {
        }

        public function processBatch(object $response): void
        {
            $this->loteProcessado($response);
        }

        protected function analisaRetorno($std): void
        {
            $this->received[] = $std;
        }
    };

    $controller->processBatch((object) [
        'cStat' => '104',
        'protNFe' => (object) [
            'attributes' => (object) ['versao' => '4.00'],
            'infProt' => (object) [
                'cStat' => '100',
                'xMotivo' => 'Autorizado o uso da NF-e',
            ],
        ],
    ]);

    $assertSame(1, count($controller->received));
    $assertSame('100', $controller->received[0]->cStat);
});

$test('lote síncrono com uma NFC-e encaminha infProt com cStat', static function () use ($assertSame): void {
    $controller = new class extends CupomFiscalController {
        public array $received = [];

        public function __construct()
        {
        }

        public function processBatch(object $response): void
        {
            $this->loteProcessado($response);
        }

        protected function analisaRetorno($std): void
        {
            $this->received[] = $std;
        }
    };

    $controller->processBatch((object) [
        'cStat' => '104',
        'protNFe' => (object) [
            'attributes' => (object) ['versao' => '4.00'],
            'infProt' => (object) [
                'cStat' => '100',
                'xMotivo' => 'Autorizado o uso da NFC-e',
            ],
        ],
    ]);

    $assertSame(1, count($controller->received));
    $assertSame('100', $controller->received[0]->cStat);
});

$test('cancelamento e CC-e da NF-e não passam pela validação de emissão', static function () use ($assertSame, $assertTrue): void {
    $cancelPayload = [
        'cnpj' => '12345678000195',
        'chave' => str_repeat('1', 44),
        'justificativa' => 'Cancelamento por erro de digitação no pedido',
    ];

    $controller = (new ReflectionClass(FiscalController::class))->newInstanceWithoutConstructor();
    foreach (['data' => $cancelPayload, 'crt' => 1] as $propertyName => $value) {
        $property = new ReflectionProperty(FiscalController::class, $propertyName);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
    $handler = new ReflectionMethod(FiscalController::class, 'handler');
    $handler->setAccessible(true);

    // Sem payload (caminho de cancelamento e CC-e) o handler é criado sem validar a emissão.
    $assertTrue($handler->invoke($controller) instanceof CRT1Controller);

    // Com o payload de cancelamento (caminho da emissão) a validação de NF-e continua valendo.
    try {
        $handler->invoke($controller, $cancelPayload);
        throw new RuntimeException('A emissão deveria rejeitar um payload sem produtos.');
    } catch (HttpException $exception) {
        $assertSame(422, $exception->status());
    }
});

$test('resultado de evento usa o cStat do infEvento, não o 128 do lote', static function () use ($assertSame): void {
    $controller = (new ReflectionClass(CRT1Controller::class))->newInstanceWithoutConstructor();
    $read = new ReflectionMethod(CRT1Controller::class, 'sefazEventResult');
    $read->setAccessible(true);

    $rejected = $read->invoke($controller, (object) [
        'cStat' => '128',
        'xMotivo' => 'Lote de evento processado',
        'retEvento' => (object) ['infEvento' => (object) ['cStat' => '573', 'xMotivo' => 'Rejeição: Duplicidade de evento']],
    ]);
    $assertSame(573, $rejected->cStat);
    $assertSame('Rejeição: Duplicidade de evento', $rejected->xMotivo);
    $assertSame(false, in_array($rejected->cStat, [135, 155], true));

    $accepted = $read->invoke($controller, (object) [
        'cStat' => '128',
        'retEvento' => [(object) ['infEvento' => (object) ['cStat' => '135', 'xMotivo' => 'Evento registrado', 'nProt' => '113260000000001']]],
    ]);
    $assertSame(135, $accepted->cStat);
    $assertSame('113260000000001', $accepted->nProt);

    $batchRejected = $read->invoke($controller, (object) ['cStat' => '215', 'xMotivo' => 'Rejeição: Falha no schema XML']);
    $assertSame(215, $batchRejected->cStat);
    $assertSame('', $batchRejected->nProt);
});

$fakeCompany = static function (array $overrides = []): object {
    return new class ($overrides) {
        private array $values;

        public function __construct(array $overrides)
        {
            $this->values = $overrides + [
                'Id' => 1,
                'Cnpj' => '01272713000177',
                'Razao_social' => 'EMPRESA TESTE LTDA',
                'Nome_fantasia' => 'EMPRESA TESTE',
                'Inscricao_estadual' => '062000004',
                'Inscricao_municipal' => '',
                'Cnae' => '',
                'Crt' => 1,
                'Logradouro' => 'RUA TESTE',
                'Numero' => '100',
                'Bairro' => 'CENTRO',
                'Codigo_municipio' => '1302603',
                'Cidade' => 'Manaus',
                'Uf' => 'AM',
                'Codigo_uf' => '13',
                'Cep' => '69000000',
                'Telefone' => '(92) 3333-4444',
                'Email' => 'teste@example.com',
                'Situacao_tributaria' => '102',
                'Tpamb' => 2,
            ];
        }

        public function __call(string $method, array $arguments)
        {
            return $this->values[substr($method, 3)] ?? null;
        }
    };
};

$nfePayload = static function (array $overrides = []): array {
    return array_replace_recursive([
        'cnpj' => '01272713000177',
        'cfop' => '5102',
        'operacao' => 'VENDA DE MERCADORIA',
        'finalidade' => 1,
        'consumidor_final' => 'S',
        'cliente' => [
            'nome' => 'CLIENTE TESTE',
            'tipo_documento' => 'CPF',
            'documento' => '52998224725',
            'endereco' => [
                'logradouro' => 'RUA A', 'numero' => '1', 'bairro' => 'CENTRO',
                'codigo_municipio' => '1302603', 'municipio' => 'Manaus', 'uf' => 'AM', 'cep' => '69000000',
            ],
        ],
        'produtos' => [
            ['codigo' => '1', 'ean' => 'SEM GTIN', 'descricao' => 'PRODUTO A', 'ncm' => '84295199', 'cfop' => '5102',
             'unidade' => 'UN', 'quantidade' => 3, 'valor' => 1.2345678, 'total' => 3.70, 'origem' => 0, 'cst_icms' => '102'],
            ['codigo' => '2', 'ean' => 'SEM GTIN', 'descricao' => 'PRODUTO B', 'ncm' => '84295199', 'cfop' => '5102',
             'unidade' => 'UN', 'quantidade' => 1, 'valor' => 6.30, 'total' => 6.30, 'origem' => 0, 'cst_icms' => '102'],
        ],
        'total' => 10.00,
        'total_frete' => 1.00,
        'pagamentos' => [['codigo' => '03', 'valorpago' => 11.00]],
    ], $overrides);
};

$nfeBuilder = static function (array $payload, array $payments, object $company): object {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function configure(array $data, array $payments, object $company): void
        {
            $this->data = $data;
            $this->produtos = $data['produtos'];
            $this->pagamentos = $payments;
            $this->company = $company;
            $this->serie = 1;
            $this->numero = 4321;
            $this->ambiente = 2;
            $this->modo_emissao = 1;
            $this->dataEmissao = '2026-12-07T10:00:00-04:00';
            $this->tipoCliente = $data['cliente']['tipo_documento'] === 'CPF' ? 'PF' : 'PJ';
            $this->indIEDest = 9;
        }

        public function build(): string
        {
            $this->montarXml();

            return (string) $this->currentXML;
        }

        public function key(): string
        {
            return (string) $this->currentChave;
        }

        public function validateContract(array $data): void
        {
            $this->validateEmissionData($data);
        }
    };
    $controller->configure($payload, $payments, $company);

    return $controller;
};

$validationTags = static function (callable $callback): array {
    try {
        $callback();
    } catch (HttpException $exception) {
        return $exception->context()['error_tags'] ?? [];
    }

    return [];
};

$hasTag = static fn(array $tags, string $needle): bool => (bool) array_filter($tags, static fn($tag) => str_contains((string) $tag, $needle));

$test('NF-e completa: vUnCom com 10 casas, cNF aleatório na chave, totais e frete rateado', static function () use ($assertSame, $assertTrue, $fakeCompany, $nfePayload, $nfeBuilder): void {
    $payment = ['indPag' => 0, 'tPag' => '03', 'valorpago' => 11.00, 'cnpj_credenciadora' => '01425787000104', 'bandeira' => '01', 'autorizacao' => 'A1B2C3'];
    $controller = $nfeBuilder($nfePayload(), [$payment], $fakeCompany());
    $xml = $controller->build();
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $text = static fn(string $tag, int $index = 0): string => (string) $dom->getElementsByTagName($tag)->item($index)?->nodeValue;

    $assertSame('1.2345678000', $text('vUnCom'));
    $assertSame('3.70', $text('vProd'));
    $cnf = $text('cNF');
    $assertTrue((bool) preg_match('/^\d{8}$/', $cnf), 'cNF deve ter 8 dígitos.');
    $assertTrue($cnf !== '02026100' && (int) $cnf !== 4321, 'cNF não pode ser fixo nem igual ao nNF.');
    $key = $controller->key();
    $assertSame(44, strlen($key));
    $assertSame($cnf, substr($key, 35, 8));
    $assertSame('NFe' . $key, $dom->getElementsByTagName('infNFe')->item(0)->getAttribute('Id'));

    // Frete de 1,00 rateado em centavos pelo valor dos itens (3,70 e 6,30).
    $assertSame('0.37', $text('vFrete', 0));
    $assertSame('0.63', $text('vFrete', 1));
    $icmsTot = $dom->getElementsByTagName('ICMSTot')->item(0);
    $tot = static fn(string $tag): string => (string) $icmsTot->getElementsByTagName($tag)->item(0)?->nodeValue;
    $assertSame('10.00', $tot('vProd'));
    $assertSame('1.00', $tot('vFrete'));
    $assertSame('11.00', $tot('vNF'));

    // Cartão: integração não integrada com credenciadora, bandeira e autorização.
    $assertSame('2', $text('tpIntegra'));
    $card = $dom->getElementsByTagName('card')->item(0);
    $assertSame('01425787000104', (string) $card->getElementsByTagName('CNPJ')->item(0)?->nodeValue);
    $assertSame('01', $text('tBand'));
    $assertSame('A1B2C3', $text('cAut'));

    // Sem cnpj_consulta nem AUTXML_CNPJ_PADRAO não há autXML.
    $assertSame(0, $dom->getElementsByTagName('autXML')->length);
    $assertSame('52998224725', (string) $dom->getElementsByTagName('dest')->item(0)->getElementsByTagName('CPF')->item(0)?->nodeValue);
});

$test('cartão sem detalhes informa apenas tpIntegra', static function () use ($assertSame, $assertTrue, $fakeCompany, $nfePayload, $nfeBuilder): void {
    $controller = $nfeBuilder($nfePayload(), [['indPag' => 0, 'tPag' => '04', 'valorpago' => 11.00]], $fakeCompany());
    $dom = new DOMDocument();
    $dom->loadXML($controller->build());

    $assertSame('2', (string) $dom->getElementsByTagName('tpIntegra')->item(0)?->nodeValue);
    $assertSame(0, $dom->getElementsByTagName('tBand')->length);
    $assertSame(0, $dom->getElementsByTagName('cAut')->length);
    $card = $dom->getElementsByTagName('card')->item(0);
    $assertSame(0, $card ? $card->getElementsByTagName('CNPJ')->length : 0);
});

$test('validação da NF-e: cliente sem documento, modo de emissão, contingência e cartão', static function () use ($assertTrue, $assertSame, $fakeCompany, $nfePayload, $nfeBuilder, $validationTags, $hasTag): void {
    $controller = $nfeBuilder($nfePayload(), [], $fakeCompany());

    $tags = $validationTags(fn() => $controller->validateContract($nfePayload(['cliente' => ['documento' => '']])));
    $assertTrue($hasTag($tags, 'cliente.documento'), 'NF-e deve exigir o documento do destinatário.');

    $tags = $validationTags(fn() => $controller->validateContract($nfePayload(['modoEmissao' => 2])));
    $assertTrue($hasTag($tags, 'modoEmissao'), 'modoEmissao 2 deveria ser rejeitado.');

    $tags = $validationTags(fn() => $controller->validateContract($nfePayload(['modoEmissao' => 7])));
    $assertTrue($hasTag($tags, 'justificativa_contingencia'), 'Contingência SVC exige justificativa.');

    $tags = $validationTags(fn() => $controller->validateContract($nfePayload(['modoEmissao' => 7, 'justificativa_contingencia' => 'SEFAZ AM fora do ar desde as 9h'])));
    $assertSame(false, $hasTag($tags, 'justificativa_contingencia'));

    $tags = $validationTags(fn() => $controller->validateContract($nfePayload([
        'pagamentos' => [['codigo' => '03', 'valorpago' => 11.00, 'cnpj_credenciadora' => '123', 'bandeira' => 'XX']],
    ])));
    $assertTrue($hasTag($tags, 'cnpj_credenciadora'), 'CNPJ da credenciadora inválido deveria ser apontado.');
    $assertTrue($hasTag($tags, 'bandeira'), 'Bandeira inválida deveria ser apontada.');
});

$test('NF-e: CST de PIS/COFINS chega ao XML com 2 dígitos e no grupo certo', static function () use ($assertSame, $fakeCompany, $nfePayload, $nfeBuilder): void {
    $payload = $nfePayload();
    $payload['produtos'][0] += ['cst_pis' => 6, 'cst_cofins' => '7'];
    $payload['produtos'][1] += ['cst_pis' => '49', 'aliquota_pis' => 0.65, 'cst_cofins' => '99', 'aliquota_cofins' => 3];
    $dom = new DOMDocument();
    $dom->loadXML($nfeBuilder($payload, [['indPag' => 0, 'tPag' => '03', 'valorpago' => 11.00]], $fakeCompany())->build());
    $cst = static fn(string $group, int $index): string => (string) $dom->getElementsByTagName($group)->item($index)?->getElementsByTagName('CST')->item(0)?->nodeValue;

    // Antes: "6" não casava com nenhum grupo da NFePHP e 49/99 viravam 06.
    $assertSame('06', $cst('PISNT', 0));
    $assertSame('07', $cst('COFINSNT', 0));
    $assertSame('49', $cst('PISOutr', 0));
    $assertSame('99', $cst('COFINSOutr', 0));
    $assertSame('0.04', (string) $dom->getElementsByTagName('PISOutr')->item(0)->getElementsByTagName('vPIS')->item(0)->nodeValue);
    $assertSame('0.19', (string) $dom->getElementsByTagName('COFINSOutr')->item(0)->getElementsByTagName('vCOFINS')->item(0)->nodeValue);
});

$test('NF-e CRT 3: CST do bloco pis/cofins com 1 dígito sai com 2', static function () use ($assertSame): void {
    $controller = new class extends CRT3Controller {
        public function __construct()
        {
        }

        public function pis(array $pis): object
        {
            $this->baseCalculo = 100.0;

            return $this->generatePisData($pis, 1);
        }

        public function cofins(array $cofins): object
        {
            $this->baseCalculo = 100.0;

            return $this->generateConfinsData($cofins, 1);
        }
    };

    $assertSame('01', $controller->pis(['cst' => 1, 'aliquota_pis' => 1.65])->CST);
    $assertSame('99', $controller->cofins(['cst' => '99', 'aliquota_cofins' => 7.6])->CST);
    $assertSame('07', $controller->pis(['cst' => '', 'aliquota_pis' => 0])->CST);
});

$test('validação da NF-e recusa CST de PIS/COFINS fora da tabela em vez de trocar por 06', static function () use ($assertTrue, $assertSame, $fakeCompany, $nfePayload, $nfeBuilder, $validationTags, $hasTag): void {
    $controller = $nfeBuilder($nfePayload(), [], $fakeCompany());
    $payload = $nfePayload();
    $payload['produtos'][0]['cst_pis'] = '10';
    $payload['produtos'][1]['cofins'] = ['cst' => '100', 'aliquota_cofins' => 7.6];
    $tags = $validationTags(fn() => $controller->validateContract($payload));
    $assertTrue($hasTag($tags, 'produtos[0].cst_pis: CST de PIS 10 inválido'), 'cst_pis 10 deveria ser recusado.');
    $assertTrue($hasTag($tags, 'produtos[1].cofins.cst: CST de COFINS 100 inválido'), 'cofins.cst 100 deveria ser recusado.');

    $payload = $nfePayload();
    $payload['produtos'][0]['cst_pis'] = '49';
    $payload['produtos'][1]['cst_cofins'] = 6;
    $assertSame(false, $hasTag($validationTags(fn() => $controller->validateContract($payload)), 'CST de'));
});

$test('CSOSN 101 exige alíquota de crédito e calcula o crédito', static function () use ($assertSame, $assertTrue): void {
    $controller = new class extends CRT1Controller {
        public function __construct()
        {
        }

        public function icmssn(array $product, string $csosn, float $base): object
        {
            return $this->buildIcmssn($product, 1, $csosn, $base);
        }
    };

    try {
        $controller->icmssn(['origem' => 0], '101', 100.0);
        throw new RuntimeException('CSOSN 101 sem alíquota de crédito foi aceito.');
    } catch (InvalidArgumentException $exception) {
        $assertTrue(str_contains($exception->getMessage(), 'aliquota_credito'));
    }

    $std = $controller->icmssn(['origem' => 0, 'aliquota_credito' => 2.5], '101', 200.0);
    $assertSame('101', (string) $std->CSOSN);
    $assertSame(5.0, (float) $std->vCredICMSSN);
});

$test('NFC-e escolhe o CSOSN do produto, depois o da empresa, depois 102', static function () use ($assertSame, $fakeCompany): void {
    $controller = (new ReflectionClass(CupomFiscalController::class))->newInstanceWithoutConstructor();
    $company = new ReflectionProperty(CupomFiscalController::class, 'company');
    $company->setAccessible(true);
    $resolve = new ReflectionMethod(CupomFiscalController::class, 'resolveCSOSN');
    $resolve->setAccessible(true);

    $company->setValue($controller, $fakeCompany(['Situacao_tributaria' => '500']));
    $assertSame('101', $resolve->invoke($controller, ['csosn' => '101', 'cst_icms' => '102']));
    $assertSame('103', $resolve->invoke($controller, ['cst_icms' => '103']));
    $assertSame('500', $resolve->invoke($controller, []));

    $company->setValue($controller, $fakeCompany(['Situacao_tributaria' => '1']));
    $assertSame('102', $resolve->invoke($controller, ['cst_icms' => '00']));
});

$test('identificador de lote tem 15 dígitos e o lock de numeração é por emitente/modelo/ambiente', static function () use ($assertSame, $assertTrue): void {
    $assertTrue((bool) preg_match('/^\d{15}$/', PendingEmissionResolver::batchId()));
    $assertSame('emissor:seq:01272713000177:65:2', FiscalSequence::lockName('01.272.713/0001-77', 65, 2));
});

$nfcePayload = static function (array $overrides = []): array {
    return array_replace_recursive([
        'cnpj' => '01272713000177',
        'cfop' => '5102',
        'produtos' => [
            ['codigo' => '1', 'ean' => 'SEM GTIN', 'descricao' => 'CAFE', 'ncm' => '09012100', 'cfop' => '5102',
             'unidade' => 'UN', 'quantidade' => 2, 'valor' => 4.995, 'total' => 9.99, 'origem' => 0, 'acrescimo' => 0.50],
        ],
        'pagamentos' => [['codigo' => '01', 'valorpago' => 20.00]],
    ], $overrides);
};

$nfceController = static function (array $payload, object $company): CupomFiscalController {
    $controller = (new ReflectionClass(CupomFiscalController::class))->newInstanceWithoutConstructor();
    foreach ([
        'data' => $payload,
        'produtos' => $payload['produtos'],
        'pagamentos' => [['indPag' => 0, 'tPag' => '01', 'valorpago' => 20.00]],
        'company' => $company,
        'serie' => 3,
        'numero' => 77,
        'ambiente' => 2,
        'modo_emissao' => (int) ($payload['modoEmissao'] ?? 1),
        'dataEmissao' => '2026-12-07T10:00:00-04:00',
    ] as $name => $value) {
        $property = new ReflectionProperty(CupomFiscalController::class, $name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }

    return $controller;
};

$test('NFC-e completa: sem destinatário, ICMSSN do produto, troco e totais da NFePHP', static function () use ($assertSame, $assertTrue, $fakeCompany, $nfcePayload, $nfceController): void {
    $payload = $nfcePayload();
    $payload['produtos'][0]['csosn'] = '103';
    $controller = $nfceController($payload, $fakeCompany());
    $build = new ReflectionMethod(CupomFiscalController::class, 'montarXml');
    $build->setAccessible(true);
    $build->invoke($controller);

    $xmlProperty = new ReflectionProperty(CupomFiscalController::class, 'currentXML');
    $xmlProperty->setAccessible(true);
    $dom = new DOMDocument();
    $dom->loadXML((string) $xmlProperty->getValue($controller));
    $text = static fn(string $tag): string => (string) $dom->getElementsByTagName($tag)->item(0)?->nodeValue;

    $assertSame('65', $text('mod'));
    $assertSame(0, $dom->getElementsByTagName('dest')->length);
    $assertSame('103', $text('CSOSN'));
    $assertSame('4.9950000000', $text('vUnCom'));
    $assertSame('0.50', $text('vOutro'));
    $assertSame('10.49', $dom->getElementsByTagName('ICMSTot')->item(0)->getElementsByTagName('vNF')->item(0)->nodeValue);
    $assertSame('9.51', $text('vTroco'));
    $assertSame(0, $dom->getElementsByTagName('infAdic')->length);
    $cnf = $text('cNF');
    $assertTrue($cnf !== '02026100' && (int) $cnf !== 77);
});

$test('validação da NFC-e: pagamento insuficiente, documento do cliente e contingência offline', static function () use ($assertTrue, $assertSame, $fakeCompany, $nfcePayload, $nfceController, $validationTags, $hasTag): void {
    $validate = new ReflectionMethod(CupomFiscalController::class, 'validateEmissionData');
    $validate->setAccessible(true);
    $run = static function (array $payload) use ($validate, $nfceController, $fakeCompany, $validationTags): array {
        $controller = $nfceController($payload, $fakeCompany());

        return $validationTags(fn() => $validate->invoke($controller));
    };

    $assertSame([], $run($nfcePayload()));
    $assertTrue($hasTag($run($nfcePayload(['pagamentos' => [['codigo' => '01', 'valorpago' => 10.00]]])), 'soma dos pagamentos'));
    $assertTrue($hasTag($run($nfcePayload(['cliente' => ['tipo_documento' => 'CPF', 'documento' => '123']])), 'cliente.documento'));
    $assertTrue($hasTag($run($nfcePayload(['modoEmissao' => 9])), 'justificativa_contingencia'));
    $assertTrue($hasTag($run($nfcePayload(['modoEmissao' => 6])), 'modoEmissao'));
    $assertTrue($hasTag($run($nfcePayload(['produtos' => [['total' => 50]]])), 'produtos[0].total'));
});

$test('NFC-e: CST de PIS/COFINS com 2 dígitos no XML e recusa de CST inválido', static function () use ($assertSame, $assertTrue, $fakeCompany, $nfcePayload, $nfceController, $validationTags, $hasTag): void {
    $payload = $nfcePayload();
    $payload['produtos'][0] += ['pis_cst' => 6, 'cst_cofins' => '49', 'aliquota_cofins' => 3];
    $controller = $nfceController($payload, $fakeCompany());
    $build = new ReflectionMethod(CupomFiscalController::class, 'montarXml');
    $build->setAccessible(true);
    $build->invoke($controller);
    $xmlProperty = new ReflectionProperty(CupomFiscalController::class, 'currentXML');
    $xmlProperty->setAccessible(true);
    $dom = new DOMDocument();
    $dom->loadXML((string) $xmlProperty->getValue($controller));
    $assertSame('06', (string) $dom->getElementsByTagName('PISNT')->item(0)?->getElementsByTagName('CST')->item(0)?->nodeValue);
    $assertSame('49', (string) $dom->getElementsByTagName('COFINSOutr')->item(0)?->getElementsByTagName('CST')->item(0)?->nodeValue);

    $validate = new ReflectionMethod(CupomFiscalController::class, 'validateEmissionData');
    $validate->setAccessible(true);
    $bad = $nfcePayload();
    $bad['produtos'][0]['pis_cst'] = '57';
    $tags = $validationTags(fn() => $validate->invoke($nfceController($bad, $fakeCompany())));
    $assertTrue($hasTag($tags, 'produtos[0].pis_cst: CST de PIS 57 inválido'), 'pis_cst 57 deveria ser recusado na NFC-e.');
});

$test('chave de API é global: o ambiente vem do cadastro da empresa', static function () use ($assertSame, $assertTrue): void {
    $key = Tokens::newApiKey();
    $assertTrue(str_starts_with($key, 'ms_key_') && strlen($key) === 47, 'formato da chave nova');
    $assertTrue(Tokens::isApiKey($key));
    // Chaves antigas continuam valendo; token de sessão (hex) não é chave de API.
    $assertTrue(Tokens::isApiKey('ms_test_' . str_repeat('a', 40)));
    $assertTrue(Tokens::isApiKey('ms_live_' . str_repeat('a', 40)));
    $assertSame(false, Tokens::isApiKey(bin2hex(random_bytes(32))));

    $tpamb = new ReflectionProperty(CompanyModel::class, 'tpamb');
    $tpamb->setAccessible(true);
    $company = (new ReflectionClass(CompanyModel::class))->newInstanceWithoutConstructor();
    $scope = new ReflectionMethod(EmissoesModel::class, 'scopeConditions');
    $scope->setAccessible(true);
    $emissions = (new ReflectionClass(EmissoesModel::class))->newInstanceWithoutConstructor();
    $conditions = static fn(): array => array_column($scope->invoke($emissions), 'sql');

    try {
        // Chave de API: a mesma chave emite em produção ou homologação conforme a empresa.
        foreach ([1, 2] as $value) {
            AuthContext::set('api_key', ['id' => 7], null, ['id' => 1]);
            $tpamb->setValue($company, $value);
            $assertSame($value, $company->getTpamb());
        }
        $assertSame(null, AuthContext::environmentFilter());
        $assertSame(['conta_id = :__conta_id'], $conditions(), 'chave de API consulta os dois ambientes');

        // Painel: o seletor de ambiente filtra as emissões, mas não muda o tpamb da empresa.
        AuthContext::set('session', ['id' => 7], AuthContext::PRODUCTION);
        $tpamb->setValue($company, 2);
        $assertSame(2, $company->getTpamb());
        $assertSame(['conta_id = :__conta_id', 'ambiente = :__ambiente'], $conditions());
        $assertSame(AuthContext::PRODUCTION, AuthContext::environmentFilter());
    } finally {
        AuthContext::reset();
    }
});

$failures = 0;
foreach ($tests as [$name, $callback]) {
    try {
        $callback();
        echo "[PASS] {$name}\n";
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDERR, "[FAIL] {$name}: {$exception->getMessage()}\n");
    }
}

echo sprintf("%d tests, %d failures.\n", count($tests), $failures);
exit($failures === 0 ? 0 : 1);
