<?php

namespace App\Enums;

/**
 * Por que a equipe tirou um registro de circulação, em categoria e não em texto livre.
 *
 * O motivo escrito (`hidden_reason`) continua existindo e continua sendo o que explica o caso. O que
 * ele não consegue é ser **lido por código**: a lacuna que a supressão deixa no histórico do chassi
 * precisa ser tratada de formas diferentes conforme a razão, e decidir isso lendo uma string digitada
 * por uma pessoa é decidir por palpite.
 *
 * A diferença que motivou o enum é esta: laudo ou OS lançado no **chassi errado** nunca foi daquele
 * carro, então ali não há lacuna nenhuma a sinalizar — marcar uma seria ruído para quem compra e
 * injustiça com quem vende. **Fraude confirmada** e **exigência legal** deixam lacuna de verdade: o
 * registro existiu sobre aquele veículo e saiu. Essa é a conta que a lápide no chassi faz
 * (App\Support\Suppression\HistoryGap) e que o número agregado da política de remoção divide
 * (App\Support\Suppression\RemovalReport), além de servir à auditoria do admin e à trilha.
 *
 * Vocabulário **compartilhado** pelos dois lados (laudo e OS), como App\Enums\VisibilityEventAction:
 * os serviços são irmãos e a equipe lê um esperando o outro.
 *
 * Não confundir com o **ocultar antigo do proprietário** (`hidden_from_public_at` com
 * `hidden_by_user_id` nulo, .ai/rules/models.md): aquilo não foi ato da equipe, não tem categoria e
 * não ganha uma retroativamente — inventar categoria para ato que não houve é o mesmo erro que o
 * backfill da trilha evitou.
 */
enum SuppressionCategory: string
{
    case WrongChassis = 'chassi_errado';
    case ConfirmedFraud = 'fraude_confirmada';
    case LegalRequirement = 'exigencia_legal';

    public function label(): string
    {
        return match ($this) {
            self::WrongChassis => 'Chassi errado',
            self::ConfirmedFraud => 'Fraude confirmada',
            self::LegalRequirement => 'Exigência legal',
        };
    }

    /**
     * O que a categoria quer dizer, em uma frase.
     *
     * É o texto da conferência pública de um código removido
     * (resources/views/public/verification-removed.blade.php), que explica as três situações em que a
     * equipe remove **sem** dizer qual delas se aplica àquele código. As frases moram aqui, e não no
     * Blade, para não divergirem dos rótulos que a equipe escolhe no admin.
     */
    public function hint(): string
    {
        return match ($this) {
            self::WrongChassis => 'O registro não era deste veículo: foi emitido ou lançado no chassi errado.',
            self::ConfirmedFraud => 'A equipe analisou e confirmou que o registro é falso.',
            self::LegalRequirement => 'Ordem judicial ou pedido de remoção que a empresa decidiu honrar.',
        };
    }

    /**
     * A supressão deixou uma lacuna no histórico **daquele** veículo?
     *
     * Falso só no chassi errado, onde o registro nunca pertenceu ao carro. É a pergunta da lápide no
     * histórico do chassi; a conferência por código não a usa, porque lá quem digita já está com o
     * documento na mão e o documento existiu de verdade.
     */
    public function leavesGapInHistory(): bool
    {
        return $this !== self::WrongChassis;
    }

    /**
     * As categorias que deixam lacuna, em valores de banco, para a consulta que conta a lápide do
     * chassi (App\Support\Suppression\HistoryGap).
     *
     * Derivada de `leavesGapInHistory()` em vez de escrita à mão: categoria nova entra na conta no
     * mesmo commit em que entra no enum, sem ninguém precisar lembrar deste método.
     *
     * @return list<string>
     */
    public static function leavingGapValues(): array
    {
        return array_values(array_map(
            fn (self $category): string => $category->value,
            array_filter(self::cases(), fn (self $category): bool => $category->leavesGapInHistory()),
        ));
    }
}
