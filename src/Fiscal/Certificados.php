<?php

declare(strict_types=1);

namespace Erp\Fiscal;

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Cofre;
use Erp\Core\Util;
use NFePHP\Common\Certificate;

/**
 * Módulo de certificados e-CPF/e-CNPJ A1.
 * O arquivo .pfx e a senha são guardados CRIPTOGRAFADOS (Cofre); nunca em texto puro.
 */
final class Certificados
{
    /**
     * Valida e guarda o certificado do morador. Desativa o anterior.
     * @return int id do certificado
     */
    public static function importar(int $moradorId, string $pfx, string $senha, ?int $usuarioId = null): int
    {
        try {
            $cert = Certificate::readPfx($pfx, $senha);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Não foi possível abrir o certificado. Confira a senha e se o arquivo é um A1 (.pfx/.p12).');
        }
        $doc = Util::soDigitos((string) ($cert->getCpf() ?: $cert->getCnpj()));
        if ($doc === '') {
            throw new \InvalidArgumentException('O certificado não tem CPF nem CNPJ (não é ICP-Brasil).');
        }
        $st = App::db()->prepare('SELECT cpf FROM moradores WHERE id = ?');
        $st->execute([$moradorId]);
        $cpfMorador = $st->fetchColumn();
        if (strlen($doc) === 11 && $cpfMorador && $cpfMorador !== $doc) {
            throw new \InvalidArgumentException('O CPF do certificado não é o CPF deste morador.');
        }
        if ($cert->isExpired()) {
            throw new \InvalidArgumentException('Este certificado está vencido.');
        }

        $db = App::db();
        $db->beginTransaction();
        $db->prepare('UPDATE certificados SET ativo = 0 WHERE morador_id = ?')->execute([$moradorId]);
        $db->prepare('INSERT INTO certificados (morador_id, titular, documento, valido_de, valido_ate, pfx_cripto, senha_cripto) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $moradorId, (string) $cert->getCompanyName(), $doc,
                $cert->getValidFrom()->format('Y-m-d H:i:s'), $cert->getValidTo()->format('Y-m-d H:i:s'),
                'pendente', 'pendente',
            ]);
        $id = (int) $db->lastInsertId();
        // O contexto inclui o id: um segredo copiado para outra linha não decifra
        $db->prepare('UPDATE certificados SET pfx_cripto = ?, senha_cripto = ? WHERE id = ?')
            ->execute([Cofre::cifrar(base64_encode($pfx), "cert:$id:pfx"), Cofre::cifrar($senha, "cert:$id:senha"), $id]);
        $db->commit();

        Auditoria::registrar('certificado_importado', 'certificados', $id, [
            'morador_id' => $moradorId, 'documento' => self::mascarar($doc), 'valido_ate' => $cert->getValidTo()->format('Y-m-d'),
        ], $usuarioId);
        return $id;
    }

    /** @return array{id:int,documento:string,certificado:Certificate}|null */
    public static function ativoDoMorador(int $moradorId): ?array
    {
        $st = App::db()->prepare('SELECT * FROM certificados WHERE morador_id = ? AND ativo = 1 ORDER BY id DESC LIMIT 1');
        $st->execute([$moradorId]);
        $c = $st->fetch();
        if (!$c) {
            return null;
        }
        $id = (int) $c['id'];
        $pfx = base64_decode(Cofre::decifrar($c['pfx_cripto'], "cert:$id:pfx"));
        $senha = Cofre::decifrar($c['senha_cripto'], "cert:$id:senha");
        return ['id' => $id, 'documento' => $c['documento'], 'certificado' => Certificate::readPfx($pfx, $senha)];
    }

    /** @return list<array{id:int,morador_id:int,morador:string,titular:string,documento:string,valido_ate:string,dias:int,ativo:int}> */
    public static function listar(): array
    {
        $rows = App::db()->query('SELECT c.id, c.morador_id, m.nome AS morador, c.titular, c.documento, c.valido_ate, c.ativo
                                  FROM certificados c JOIN moradores m ON m.id = c.morador_id ORDER BY c.ativo DESC, c.valido_ate DESC')->fetchAll();
        foreach ($rows as &$r) {
            $r['dias'] = (int) floor((strtotime($r['valido_ate']) - time()) / 86400);
            $r['documento'] = self::mascarar($r['documento']);
        }
        return $rows;
    }

    public static function desativar(int $id, ?int $usuarioId = null): void
    {
        App::db()->prepare('UPDATE certificados SET ativo = 0 WHERE id = ?')->execute([$id]);
        Auditoria::registrar('certificado_desativado', 'certificados', $id, null, $usuarioId);
    }

    public static function mascarar(string $doc): string
    {
        return strlen($doc) === 11 ? '***.' . substr($doc, 3, 3) . '.' . substr($doc, 6, 3) . '-**' : $doc;
    }
}
