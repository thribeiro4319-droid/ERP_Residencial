<?php

declare(strict_types=1);

namespace Erp\Auth;

use Erp\Core\App;

/** Usuário logado e o que ele pode ver/editar. */
final class Usuario
{
    /** @var array<int,string>|null morador_id => 'ver'|'editar' */
    private ?array $acessos = null;

    public function __construct(
        public readonly int $id,
        public readonly string $nome,
        public readonly string $email,
        public readonly string $papel,
        public readonly ?int $moradorId,
    ) {
    }

    public static function carregar(int $id): ?self
    {
        $st = App::db()->prepare('SELECT * FROM usuarios WHERE id = ? AND ativo = 1');
        $st->execute([$id]);
        $u = $st->fetch();
        return $u ? new self((int) $u['id'], $u['nome'], $u['email'], $u['papel'], $u['morador_id'] !== null ? (int) $u['morador_id'] : null) : null;
    }

    public function admin(): bool
    {
        return $this->papel === 'admin';
    }

    /** @return array<int,string> */
    public function acessos(): array
    {
        if ($this->acessos === null) {
            $this->acessos = [];
            if ($this->admin()) {
                foreach (App::db()->query('SELECT id FROM moradores')->fetchAll() as $m) {
                    $this->acessos[(int) $m['id']] = 'editar';
                }
            } else {
                if ($this->moradorId !== null) {
                    $this->acessos[$this->moradorId] = $this->papel === 'leitura' ? 'ver' : 'editar';
                }
                $st = App::db()->prepare('SELECT morador_id, nivel FROM permissoes WHERE usuario_id = ?');
                $st->execute([$this->id]);
                foreach ($st->fetchAll() as $p) {
                    $nivel = $this->papel === 'leitura' ? 'ver' : $p['nivel'];
                    $atual = $this->acessos[(int) $p['morador_id']] ?? null;
                    if ($atual !== 'editar') {
                        $this->acessos[(int) $p['morador_id']] = $nivel;
                    }
                }
            }
        }
        return $this->acessos;
    }

    public function podeVer(?int $moradorId): bool
    {
        // Lançamentos sem morador são da casa: visíveis para todos os usuários
        return $moradorId === null || isset($this->acessos()[$moradorId]);
    }

    public function podeEditar(?int $moradorId): bool
    {
        if ($this->papel === 'leitura') {
            return false;
        }
        return $moradorId === null ? true : (($this->acessos()[$moradorId] ?? null) === 'editar');
    }

    /**
     * Filtro SQL de visibilidade. Ex.: "WHERE " . $u->filtroSql('l.morador_id')
     * @return string condição segura (só inteiros)
     */
    public function filtroSql(string $coluna): string
    {
        $ids = array_map('intval', array_keys($this->acessos()));
        $in = $ids ? implode(',', $ids) : '0';
        return "($coluna IS NULL OR $coluna IN ($in))";
    }
}
