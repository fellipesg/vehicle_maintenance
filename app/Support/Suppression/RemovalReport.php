<?php

namespace App\Support\Suppression;

use App\Enums\SuppressionCategory;
use App\Enums\VisibilityEventAction;
use App\Support\DisplayTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Quantos registros a equipe removeu nos últimos 12 meses, por categoria de motivo. É o número
 * agregado da política de remoção (resources/views/legal/document.blade.php, rota `legal.removals`).
 *
 * Por que publicar: política não declarada é lida como política arbitrária, e o agregado não custa
 * privacidade nenhuma — ele não diz veículo, proprietário, oficina nem data de caso nenhum. Quem lê
 * a lápide de um chassi (App\Support\Suppression\HistoryGap) consegue conferir se aquilo é rotina ou
 * exceção, que é a pergunta que a confiança no histórico depende de responder.
 *
 * A conta vem da **trilha** (`maintenance_visibility_events` e `inspection_visibility_events`), não
 * das colunas de estado: devolver um registro ao histórico zera o estado, e um registro que esteve
 * fora do ar por três meses foi removido de verdade. A trilha é append-only e é a única que lembra.
 *
 * Conta **registros, não atos**: um registro removido, devolvido e removido outra vez é um registro,
 * e a categoria que vale é a da remoção mais recente na janela. Sem isso o total e a divisão por
 * categoria discordariam, e número publicado que não fecha é pior que número nenhum.
 *
 * Os eventos da janela são lidos em memória de propósito: a trilha tem uma linha por supressão e por
 * devolução de toda a história do produto — dezenas, não milhões —, e fazer a distinção "último
 * evento de cada registro" em SQL custaria uma window function em troca de nada. Se um dia a tabela
 * crescer, a conta sobe para o banco e ganha índice em `occurred_at`; a forma pública daqui não muda.
 */
final readonly class RemovalReport
{
    /**
     * @param  list<array{label: string, count: int}>  $byCategory
     */
    public function __construct(
        public int $total,
        public array $byCategory,
        public CarbonInterface $since,
    ) {}

    public static function lastTwelveMonths(): self
    {
        $since = DisplayTime::now()->subYear()->startOfDay();

        $categoryByRecord = [
            ...self::latestCategoryByRecord('maintenance_visibility_events', 'maintenance_id', 'os', $since),
            ...self::latestCategoryByRecord('inspection_visibility_events', 'vehicle_inspection_id', 'ldo', $since),
        ];

        $counts = array_count_values(array_map(
            fn (?string $category): string => $category ?? '',
            $categoryByRecord,
        ));

        $byCategory = [];

        foreach (SuppressionCategory::cases() as $category) {
            $byCategory[] = ['label' => $category->label(), 'count' => $counts[$category->value] ?? 0];
        }

        // As linhas anteriores à categoria obrigatória seguem sem categoria, e não ganham uma
        // retroativa: inventar classificação para decisão que ninguém classificou é o mesmo erro que
        // o backfill da trilha evitou (.ai/rules/models.md).
        if (($counts[''] ?? 0) > 0) {
            $byCategory[] = ['label' => 'Não classificado', 'count' => $counts['']];
        }

        return new self(count($categoryByRecord), $byCategory, $since);
    }

    public function exists(): bool
    {
        return $this->total > 0;
    }

    /**
     * "3 registros removidos", "1 registro removido".
     */
    public function totalLabel(): string
    {
        return $this->total.' '.($this->total === 1 ? 'registro removido' : 'registros removidos');
    }

    /**
     * A categoria da remoção mais recente de cada registro na janela, indexada por documento + id
     * para a OS 7 não se confundir com o laudo 7.
     *
     * @return array<string, ?string>
     */
    private static function latestCategoryByRecord(string $table, string $recordKey, string $prefix, CarbonInterface $since): array
    {
        $events = DB::table($table)
            ->where('action', VisibilityEventAction::Hidden->value)
            // `$since` é o começo do dia no fuso de exibição; a coluna grava em UTC
            // (App\Support\DisplayTime), e o binding sai no fuso da instância.
            ->where('occurred_at', '>=', $since->copy()->utc())
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get([$recordKey, 'reason_category']);

        $categories = [];

        foreach ($events as $event) {
            $category = $event->reason_category;
            $categories[$prefix.'-'.$event->{$recordKey}] = is_string($category) && $category !== '' ? $category : null;
        }

        return $categories;
    }
}
