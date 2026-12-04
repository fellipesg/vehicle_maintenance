{{--
    A lápide do chassi: "1 registro removido pela equipe em 12/2026", e nada mais do registro.

    Suprimir um registro muda o número de manutenções, o hodômetro e a faixa de procedência sem
    explicação visível — "carro sem histórico" fica indistinguível de "histórico suprimido". Esta
    linha contabiliza a lacuna. Ela não diz qual registro saiu, de que oficina, nem por quê: isso
    seria republicar o que foi tirado de circulação, ou publicar análise interna sobre um carro à
    venda. A categoria do motivo fica com a equipe (App\Enums\SuppressionCategory).

    Quem decide se a lacuna existe é App\Support\Suppression\HistoryGap, não esta view: registro
    lançado no chassi errado nunca foi deste carro e não ganha marcador.

    Aparece em x-vehicle.detail (todos os portais e a busca por identificador) e, em HTML próprio, no
    PDF do histórico — o documento que o comprador leva (.ai/rules/pdfs.md).

    A moldura é a do aviso de procedência (maintenances/_declared-notice): tracejada, cinza e
    `role="note"`. Não é x-ui.alert de propósito — alerta interrompe e pede ação, e isto é um fato da
    ficha, que não deve soar como acusação contra quem vende o carro.

    Props:
    - gap: App\Support\Suppression\HistoryGap (obrigatório). Sem lacuna, nada é desenhado.

    Ex.: <x-vehicle.removed-records :gap="\App\Support\Suppression\HistoryGap::forVehicle($vehicle)" />
--}}
@props(['gap'])

@if($gap->exists())
    <div
        class="flex items-start gap-3 rounded-card border border-dashed border-border-strong bg-surface-muted p-4 text-sm"
        role="note"
        aria-labelledby="aviso-registros-removidos-titulo"
        data-slot="vehicle-removed-records"
    >
        <x-ui.icon name="eye-slash" class="mt-0.5 size-4 text-muted-foreground" />
        <div class="min-w-0 space-y-1">
            <p id="aviso-registros-removidos-titulo" class="font-semibold text-foreground">{{ $gap->headline() }}</p>
            <p class="text-muted-foreground">
                O conteúdo do registro não é exibido. Quem remove é a equipe do RevisaLog, com responsável e motivo registrados:
                <x-ui.link :href="route('legal.removals')" variant="inline">o que removemos e a pedido de quem</x-ui.link>.
            </p>
        </div>
    </div>
@endif
