<?php

namespace App\Support\Suppression;

use App\Enums\SuppressionCategory;
use App\Models\Maintenance;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Support\DisplayTime;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * A lacuna que a supressão deixou no histórico **deste** chassi: quantos registros a equipe tirou de
 * circulação e quando foi a remoção mais recente. É o que a ficha do veículo e o PDF do histórico
 * anotam, sem conteúdo nenhum do registro (resources/views/components/vehicle/removed-records.blade.php).
 *
 * Por que a conta existe: suprimir um registro faz o número de manutenções, o hodômetro e a faixa de
 * procedência mudarem sem explicação visível, e "carro sem histórico" fica indistinguível de
 * "histórico suprimido". Confiança num produto de procedência não vem de não haver lacuna — vem de a
 * lacuna ser contabilizada.
 *
 * Três decisões no que entra na conta:
 *
 * - **Só supressão da equipe**, e a exigência de ator identificado é só na OS
 *   (`hidden_by_user_id` não nulo). `maintenances` tem as linhas do fluxo antigo, em que o próprio
 *   proprietário se opunha à publicação: aquilo não é ato da equipe, e anunciá-lo republicaria parte
 *   do que ele se opôs a publicar — é a mesma distinção que
 *   `Maintenance::scopeCountsTowardOdometer` e a página de código removido fazem. No laudo esse
 *   fluxo nunca existiu: `hidden_*` do laudo só é escrito por
 *   App\Services\Inspection\InspectionPublicVisibilityService, então toda linha suprimida é
 *   supressão de equipe, inclusive as de `hidden_by_user_id` nulo (admin excluído depois; a FK é
 *   `nullOnDelete`). Exigir ator ali esconderia uma lacuna que o 410 e o número agregado da política
 *   contam — é a mesma assimetria que o backfill da trilha já fez
 *   (.ai/rules/models.md, .ai/rules/public-lookup.md).
 * - **Só categoria que deixa lacuna de verdade** (`SuppressionCategory::leavesGapInHistory`).
 *   Registro lançado no chassi errado nunca foi deste carro: marcar lacuna ali é ruído para quem
 *   compra e injustiça com quem vende, e no chassi certo não há lacuna nenhuma a mostrar.
 * - **Categoria nula conta**, porque "não classificado" não é afirmação de que a lacuna não existe. A
 *   única categoria que dispensa o marcador afirma algo positivo ("este registro não era deste
 *   veículo"), e isso alguém precisa ter afirmado; na ausência disso, a conta não inventa.
 *
 * A conta é do **chassi**, não do leitor: ela é a mesma para o dono, para a oficina, para o lojista e
 * para quem faz a busca, porque o número existe justamente para chegar a quem está comprando. Por
 * isso ela não passa por `visibleInHistoryTo` nem pelo recorte de tenant — mas também não revela
 * nada do registro além de que ele existiu e do mês em que saiu.
 */
final readonly class HistoryGap
{
    public function __construct(public int $count, public ?CarbonInterface $latestRemovedAt) {}

    public static function forVehicle(Vehicle $vehicle): self
    {
        $maintenances = self::summarize(Maintenance::query(), $vehicle, requiresTeamActor: true);
        $inspections = self::summarize(VehicleInspection::query(), $vehicle, requiresTeamActor: false);

        $latest = collect([$maintenances['latest'], $inspections['latest']])
            ->filter()
            ->max();

        return new self(
            $maintenances['count'] + $inspections['count'],
            $latest instanceof CarbonInterface ? $latest : null,
        );
    }

    public static function empty(): self
    {
        return new self(0, null);
    }

    public function exists(): bool
    {
        return $this->count > 0 && $this->latestRemovedAt !== null;
    }

    /**
     * A lápide, em uma linha: "1 registro removido pela equipe em 12/2026".
     *
     * Só o **mês**, como na página de código removido: o dia aproximaria a remoção de um evento
     * datável (a venda, a oficina, o laudo), e o que o comprador precisa saber é que houve remoção e
     * quando, não em qual terça-feira.
     */
    public function headline(): string
    {
        $month = DisplayTime::local($this->latestRemovedAt)?->format('m/Y') ?? '';

        return $this->count === 1
            ? '1 registro removido pela equipe em '.$month
            : $this->count.' registros removidos pela equipe, o mais recente em '.$month;
    }

    /**
     * Uma consulta agregada por documento (OS e laudo), não quatro: a ficha já faz consulta bastante.
     *
     * `$requiresTeamActor` é a assimetria entre as duas tabelas, não um parâmetro de conveniência:
     * verdadeiro na OS, onde ator nulo é o ocultar antigo do proprietário; falso no laudo, onde ator
     * nulo é supressão de equipe cujo admin foi excluído depois.
     *
     * @param  Builder<Maintenance>|Builder<VehicleInspection>  $query
     * @return array{count: int, latest: ?CarbonInterface}
     */
    private static function summarize(Builder $query, Vehicle $vehicle, bool $requiresTeamActor): array
    {
        $row = $query
            ->where('vehicle_id', $vehicle->id)
            ->whereNotNull('hidden_from_public_at')
            ->when($requiresTeamActor, fn (Builder $inner): Builder => $inner->whereNotNull('hidden_by_user_id'))
            ->where(fn (Builder $inner): Builder => $inner
                ->whereNull('hidden_reason_category')
                ->orWhereIn('hidden_reason_category', SuppressionCategory::leavingGapValues()))
            ->reorder()
            ->selectRaw('count(*) as gap_count, max(hidden_from_public_at) as gap_latest')
            ->first();

        $latest = $row?->getAttribute('gap_latest');

        return [
            'count' => (int) ($row?->getAttribute('gap_count') ?? 0),
            // `max()` de coluna sem cast volta string no Postgres e no SQLite; o driver que devolver
            // objeto de data também serve.
            'latest' => match (true) {
                $latest instanceof CarbonInterface => $latest,
                $latest instanceof DateTimeInterface => Carbon::instance($latest),
                is_string($latest) && $latest !== '' => Carbon::parse($latest),
                default => null,
            },
        ];
    }
}
