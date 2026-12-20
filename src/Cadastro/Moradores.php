<?php

declare(strict_types=1);

namespace Erp\Cadastro;

use Erp\Core\App;
use Erp\Core\Auditoria;
use Erp\Core\Util;

final class Moradores
{
    public static function listar(bool $soAtivos = false): array
    {
        return App::db()->query('SELECT * FROM moradores' . ($soAtivos ? ' WHERE ativo = 1' : '') . ' ORDER BY nome')->fetchAll();
    }

    public static function buscar(int $id): ?array
    {
        $st = App::db()->prepare('SELECT * FROM moradores WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Encontra o morador pelo número do WhatsApp (tolerando o 9º dígito de celulares brasileiros). */
    public static function porWhatsapp(string $numero): ?array
    {
        $numero = Util::soDigitos($numero);
        if ($numero === '') {
            return null;
        }
        foreach (App::db()->query('SELECT * FROM moradores WHERE ativo = 1 AND whatsapp IS NOT NULL')->fetchAll() as $m) {
            if ($m['whatsapp'] === $numero || self::semNono($m['whatsapp']) === self::semNono($numero)) {
                return $m;
            }
        }
        return null;
    }

    private static function semNono(string $n): string
    {
        return (strlen($n) === 13 && str_starts_with($n, '55') && $n[4] === '9') ? substr($n, 0, 4) . substr($n, 5) : $n;
    }

    public static function cpfValido(string $cpf): bool
    {
        $cpf = Util::soDigitos($cpf);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $s = 0;
            for ($i = 0; $i < $t; $i++) {
                $s += (int) $cpf[$i] * (($t + 1) - $i);
            }
            if ((int) $cpf[$t] !== ((10 * $s) % 11) % 10) {
                return false;
            }
        }
        return true;
    }

    /** @param array{nome:string,cpf:?string,whatsapp:?string,email:?string,uf:?string,autoriza_busca_fiscal:bool,ativo:bool} $d */
    public static function salvar(?int $id, array $d, ?int $usuarioId): int
    {
        $cpf = Util::soDigitos($d['cpf'] ?? '') ?: null;
        if ($cpf !== null && !self::cpfValido($cpf)) {
            throw new \InvalidArgumentException('CPF inválido');
        }
        $whats = Util::soDigitos($d['whatsapp'] ?? '') ?: null;
        if ($whats !== null && strlen($whats) <= 11) {
            $whats = '55' . $whats; // assume Brasil
        }
        $vals = [trim($d['nome']), $cpf, $whats, trim((string) ($d['email'] ?? '')) ?: null, strtoupper((string) ($d['uf'] ?? 'SP')) ?: 'SP',
            (int) !empty($d['autoriza_busca_fiscal']), (int) ($d['ativo'] ?? true)];
        $db = App::db();
        if ($id) {
            $db->prepare('UPDATE moradores SET nome=?, cpf=?, whatsapp=?, email=?, uf=?, autoriza_busca_fiscal=?, ativo=? WHERE id=?')->execute([...$vals, $id]);
            Auditoria::registrar('morador_alterado', 'moradores', $id, ['autoriza_busca_fiscal' => $vals[5], 'ativo' => $vals[6]], $usuarioId);
            return $id;
        }
        $db->prepare('INSERT INTO moradores (nome, cpf, whatsapp, email, uf, autoriza_busca_fiscal, ativo) VALUES (?,?,?,?,?,?,?)')->execute($vals);
        $id = (int) $db->lastInsertId();
        Auditoria::registrar('morador_criado', 'moradores', $id, ['nome' => $vals[0]], $usuarioId);
        return $id;
    }

    /** LGPD: exporta tudo o que o sistema guarda sobre o morador. */
    public static function exportarDados(int $id): array
    {
        $db = App::db();
        $q = static function (string $sql) use ($db, $id) {
            $st = $db->prepare($sql);
            $st->execute([$id]);
            return $st->fetchAll();
        };
        return [
            'morador' => self::buscar($id),
            'usuarios' => $q('SELECT id, nome, email, papel, mfa_ativo, ultimo_login, criado_em FROM usuarios WHERE morador_id = ?'),
            'lancamentos' => $q('SELECT * FROM lancamentos WHERE morador_id = ?'),
            'documentos' => $q('SELECT id, origem, tipo, nome_original, sha256, chave_acesso, recebido_em, reter_ate FROM documentos WHERE morador_id = ?'),
            'certificados' => $q('SELECT id, titular, valido_de, valido_ate, ativo, criado_em FROM certificados WHERE morador_id = ?'),
            'cartoes' => $q('SELECT id, nome, final4, dia_fechamento, dia_vencimento FROM cartoes WHERE morador_id = ?'),
            'gerado_em' => date('c'),
        ];
    }
}
