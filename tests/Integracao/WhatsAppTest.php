<?php

declare(strict_types=1);

namespace Erp\Testes\Integracao;

use Erp\Core\App;
use Erp\Core\Cofre;
use Erp\Documentos\LeitorIA;
use Erp\Documentos\PortalNfce;
use Erp\WhatsApp\AssinaturaInvalida;
use Erp\WhatsApp\Central;
use Erp\WhatsApp\MetaCloud;
use Erp\WhatsApp\Waha;
use Erp\Testes\TesteBase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Ponta a ponta do WhatsApp com um WAHA de teste (respostas HTTP gravadas):
 * webhook -> fila -> download -> OCR/XML -> validação -> classificação -> lançamento -> confirmação.
 */
final class WhatsAppTest extends TesteBase
{
    private array $historico = [];
    private MockHandler $mock;

    protected function setUp(): void
    {
        parent::setUp();
        Cofre::guardar('waha_api_key', 'chave-api-teste');
        Cofre::guardar('waha_hmac_key', 'chave-hmac-teste');
        App::definirOpcao('waha_url', 'http://waha:3000');
        $this->historico = [];
        $this->mock = new MockHandler();
        LeitorIA::usarSubstituto(null);
        PortalNfce::usarHttp(null);
    }

    private function central(): Central
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->historico));
        $http = new Client(['handler' => $stack]);
        return new Central(['waha' => new Waha($http), 'meta' => new MetaCloud($http)]);
    }

    private function evento(array $payload): array
    {
        $corpo = json_encode(['event' => 'message', 'session' => 'default', 'payload' => $payload]);
        return [$corpo, ['X-Webhook-Hmac' => hash_hmac('sha512', $corpo, 'chave-hmac-teste'), 'X-Webhook-Hmac-Algorithm' => 'sha512']];
    }

    private function enviosParaWaha(): array
    {
        $out = [];
        foreach ($this->historico as $h) {
            if (str_ends_with((string) $h['request']->getUri(), '/api/sendText')) {
                $out[] = json_decode((string) $h['request']->getBody(), true);
            }
        }
        return $out;
    }

    public function testXmlPeloWhatsappDoInicioAoFim(): void
    {
        $m = $this->criarMorador();
        $central = $this->central();
        [$corpo, $cab] = $this->evento([
            'id' => 'false_5511987654321@c.us_AAA', 'from' => '5511987654321@c.us', 'fromMe' => false, 'body' => '',
            'hasMedia' => true, 'media' => ['url' => 'http://localhost:3000/api/files/default/AAA.xml', 'mimetype' => 'application/xml', 'filename' => 'nota.xml'],
        ]);
        $this->mock->append(new Response(200, ['Content-Type' => 'application/xml'], $this->fixture('nfe-proc.xml'))); // download
        $this->mock->append(new Response(201, [], '{}')); // confirmação

        $ids = $central->receber('waha', $corpo, $cab);
        $this->assertCount(1, $ids);
        $central->processar($ids[0]);

        // Download feito pela rede interna, com a chave da API
        $download = $this->historico[0]['request'];
        $this->assertSame('http://waha:3000/api/files/default/AAA.xml', (string) $download->getUri());
        $this->assertSame('chave-api-teste', $download->getHeaderLine('X-Api-Key'));

        $l = App::db()->query('SELECT l.*, c.nome AS categoria FROM lancamentos l JOIN categorias c ON c.id = l.categoria_id')->fetch();
        $this->assertSame('77.80', $l['valor']);
        $this->assertSame('Farmácia', $l['categoria']);
        $this->assertSame((string) $m, (string) $l['morador_id']);
        $this->assertSame('confirmado', $l['status']);
        $this->assertNotNull($l['documento_id']);

        $envios = $this->enviosParaWaha();
        $this->assertCount(1, $envios);
        $this->assertSame('5511987654321@c.us', $envios[0]['chatId']);
        $this->assertStringContainsString('✅ Despesa lançada', $envios[0]['text']);
        $this->assertStringContainsString('R$ 77,80', $envios[0]['text']);

        // A Meta/WAHA reenvia o mesmo webhook: ignorado
        $this->assertSame([], $central->receber('waha', $corpo, $cab));
    }

    public function testMesmaNotaDuasVezesAvisaQueJaEstavaLancada(): void
    {
        $this->criarMorador();
        $central = $this->central();
        foreach (['M1', 'M2'] as $id) {
            [$corpo, $cab] = $this->evento(['id' => $id, 'from' => '5511987654321@c.us', 'hasMedia' => true,
                'media' => ['url' => "http://x/api/files/default/$id.xml", 'mimetype' => 'text/xml', 'filename' => 'n.xml']]);
            $this->mock->append(new Response(200, [], $this->fixture('nfe-proc.xml')), new Response(201, [], '{}'));
            $central->processar($central->receber('waha', $corpo, $cab)[0]);
        }
        $this->assertSame(1, $this->contar('lancamentos'));
        $envios = $this->enviosParaWaha();
        $this->assertStringContainsString('já estava lançado', $envios[1]['text']);
    }

    public function testFotoDoCupomLidaPorIa(): void
    {
        $this->criarMorador();
        LeitorIA::usarSubstituto(fn () => [
            'e_documento_financeiro' => true, 'tipo_documento' => 'cupom', 'tipo_lancamento' => 'despesa',
            'estabelecimento' => 'Posto Ipiranga Centro', 'cnpj' => '33.444.555/0001-66', 'data' => '2026-12-19', 'valor_total' => 250.0,
            'chave_acesso' => null, 'forma_pagamento' => 'debito', 'parcelas' => 1, 'categoria' => 'Combustível',
            'itens' => [['descricao' => 'GASOLINA COMUM', 'quantidade' => 40.0, 'valor_unitario' => 6.25, 'valor_total' => 250.0]],
        ]);
        $central = $this->central();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        [$corpo, $cab] = $this->evento(['id' => 'F1', 'from' => '5511987654321@c.us', 'hasMedia' => true,
            'media' => ['url' => 'http://x/api/files/default/F1.png', 'mimetype' => 'image/png']]);
        $this->mock->append(new Response(200, [], $png), new Response(201, [], '{}'));
        $central->processar($central->receber('waha', $corpo, $cab)[0]);

        $l = App::db()->query('SELECT * FROM lancamentos')->fetch();
        $this->assertSame('250.00', $l['valor']);
        $this->assertSame('33444555000166', $l['cnpj_emitente']);
        $this->assertSame('debito', $l['forma_pagamento']);
        $this->assertSame(1, $this->contar('itens'));
        $this->assertSame(1, $this->contar('documentos', "tipo = 'cupom' AND mime = 'image/png'"));
    }

    public function testLinkDoQrCodeConsultaPaginaDaSefaz(): void
    {
        $this->criarMorador();
        $portal = new MockHandler([new Response(200, [], $this->fixture('nfce-portal.html'))]);
        PortalNfce::usarHttp(new Client(['handler' => HandlerStack::create($portal)]));
        $central = $this->central();
        [$corpo, $cab] = $this->evento(['id' => 'T1', 'from' => '5511987654321@c.us', 'hasMedia' => false,
            'body' => 'https://www.nfce.fazenda.sp.gov.br/qrcode?p=35261212345678000199650010000012341000123451|2|1|1|ABCDEF']);
        $this->mock->append(new Response(201, [], '{}'));
        $central->processar($central->receber('waha', $corpo, $cab)[0]);

        $l = App::db()->query('SELECT l.*, c.nome AS cat FROM lancamentos l JOIN categorias c ON c.id = l.categoria_id')->fetch();
        $this->assertSame('44.37', $l['valor']);
        $this->assertSame('65', $l['modelo']);
        $this->assertSame('Mercado', $l['cat']);
        $this->assertSame(2, $this->contar('itens'));
    }

    public function testNumeroNaoCadastradoEAssinaturaInvalida(): void
    {
        $this->criarMorador();
        $central = $this->central();
        [$corpo, $cab] = $this->evento(['id' => 'X1', 'from' => '5521999990000@c.us', 'body' => 'oi']);
        $this->assertSame([], $central->receber('waha', $corpo, $cab));
        $this->assertSame(1, $this->contar('whatsapp_fila', "status = 'ignorado'"));

        $this->expectException(AssinaturaInvalida::class);
        $central->receber('waha', $corpo, ['X-Webhook-Hmac' => 'falsa']);
    }

    public function testIgnoraGruposEMensagensProprias(): void
    {
        $this->criarMorador();
        $central = $this->central();
        foreach ([['from' => '123@g.us', 'body' => 'x'], ['from' => '5511987654321@c.us', 'fromMe' => true, 'body' => 'x']] as $i => $p) {
            [$corpo, $cab] = $this->evento(['id' => "G$i"] + $p);
            $this->assertSame([], $central->receber('waha', $corpo, $cab));
        }
        $this->assertSame(0, $this->contar('whatsapp_fila'));
    }

    public function testNumeroOcultoLidEConvertido(): void
    {
        $this->criarMorador();
        $this->mock->append(new Response(200, [], json_encode(['lid' => '999@lid', 'pn' => '5511987654321@c.us'])));
        [$corpo, $cab] = $this->evento(['id' => 'L1', 'from' => '999@lid', 'body' => 'teste']);
        $ids = $this->central()->receber('waha', $corpo, $cab);
        $this->assertCount(1, $ids);
        $this->assertStringEndsWith('/api/default/lids/999%40lid', (string) $this->historico[0]['request']->getUri());
    }

    public function testRecuperacaoDeFalhas(): void
    {
        $this->criarMorador();
        $central = $this->central();
        [$corpo, $cab] = $this->evento(['id' => 'R1', 'from' => '5511987654321@c.us', 'hasMedia' => true,
            'media' => ['url' => 'http://x/api/files/default/R1.xml', 'mimetype' => 'application/xml']]);
        $id = $central->receber('waha', $corpo, $cab)[0];

        // 1ª tentativa: WAHA fora do ar
        $this->mock->append(new Response(502, [], 'Bad Gateway'));
        $central->processar($id);
        $this->assertSame(1, $this->contar('whatsapp_fila', "status = 'erro'"));
        $this->assertSame(0, $this->contar('lancamentos'));

        // Ainda não chegou a hora da retentativa
        $this->assertSame(0, $central->processarPendentes());
        App::db()->exec('UPDATE whatsapp_fila SET proxima_tentativa = NOW() - INTERVAL 1 MINUTE');

        // 2ª tentativa: download ok, mas o envio da confirmação falha
        $this->mock->append(new Response(200, [], $this->fixture('nfe-proc.xml')), new Response(500, [], 'erro'));
        $this->assertSame(1, $central->processarPendentes());
        $this->assertSame(1, $this->contar('lancamentos'));
        $this->assertSame(1, $this->contar('whatsapp_saida', "status = 'erro'"));

        // Confirmação reenviada depois
        App::db()->exec('UPDATE whatsapp_saida SET proxima_tentativa = NOW() - INTERVAL 1 MINUTE');
        $this->mock->append(new Response(201, [], '{}'));
        $this->assertSame(1, $central->enviarPendentes());
        $this->assertSame(1, $this->contar('whatsapp_saida', "status = 'enviado'"));
    }

    public function testProvedorMetaComoAlternativa(): void
    {
        $this->criarMorador();
        Cofre::guardar('meta_app_secret', 'segredo-meta');
        Cofre::guardar('meta_access_token', 'token');
        App::definirOpcao('meta_phone_number_id', '123');
        $corpo = json_encode(['entry' => [['changes' => [['value' => ['messages' => [
            ['id' => 'wamid.1', 'from' => '5511987654321', 'type' => 'text', 'text' => ['body' => 'olá']],
        ]]]]]]]);
        $ids = $this->central()->receber('meta', $corpo, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $corpo, 'segredo-meta')]);
        $this->assertCount(1, $ids);
        $this->mock->append(new Response(200, [], '{}'));
        $this->central()->processar($ids[0]);
        $env = json_decode((string) end($this->historico)['request']->getBody(), true);
        $this->assertSame('whatsapp', $env['messaging_product']);
        $this->assertStringContainsString('Envie a foto', $env['text']['body']);
    }

    public function testConectarSessaoWahaComWebhookAssinadoEQrCode(): void
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->historico));
        $waha = new Waha(new Client(['handler' => $stack]));
        $this->mock->append(
            new Response(404, [], '{}'),                                   // sessão ainda não existe
            new Response(201, [], '{"name":"default","status":"STOPPED"}'),
            new Response(201, [], '{"name":"default","status":"STARTING"}'),
            new Response(200, [], '{"name":"default","status":"SCAN_QR_CODE","me":null}'),
            new Response(200, [], '{"mimetype":"image/png","data":"iVBORw0KGgo="}'),
        );
        $waha->conectar('http://app/webhook/waha.php');
        $criar = $this->historico[1]['request'];
        $this->assertSame('POST', $criar->getMethod());
        $this->assertSame('/api/sessions', $criar->getUri()->getPath());
        $this->assertSame('chave-api-teste', $criar->getHeaderLine('X-Api-Key'));
        $corpo = json_decode((string) $criar->getBody(), true);
        $this->assertSame('http://app/webhook/waha.php', $corpo['config']['webhooks'][0]['url']);
        $this->assertSame('chave-hmac-teste', $corpo['config']['webhooks'][0]['hmac']['key']);
        $this->assertSame(['message'], $corpo['config']['webhooks'][0]['events']);
        $this->assertSame('/api/sessions/default/start', $this->historico[2]['request']->getUri()->getPath());
        $this->assertSame('SCAN_QR_CODE', $waha->situacao()['status']);
        $this->assertSame('iVBORw0KGgo=', $waha->qrCode());
        $this->assertSame('application/json', $this->historico[4]['request']->getHeaderLine('Accept'));
    }

    public function testLegendaDaFotoDefineParcelasEFormaDePagamento(): void
    {
        $n = new \Erp\Documentos\Nota();
        Central::aplicarLegenda($n, '3x no cartão');
        $this->assertSame(3, $n->parcelas);
        $this->assertSame('credito', $n->formaPagamento);
        $n = new \Erp\Documentos\Nota();
        Central::aplicarLegenda($n, 'paguei no Pix');
        $this->assertSame(1, $n->parcelas);
        $this->assertSame('pix', $n->formaPagamento);
        $n = new \Erp\Documentos\Nota();
        Central::aplicarLegenda($n, null);
        $this->assertNull($n->formaPagamento);
    }
}
