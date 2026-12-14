{{--
    Liga ou desliga "Vistoria cautelar" (App\Features\VehicleInspections) em uma conta de oficina ou
    na oficina dela, pelo painel admin. Desligada é o padrão, e quem emite laudo é escolha de um
    humano, oficina por oficina: aprovação diz que a empresa existe, não que ela atesta o carro de
    terceiro. O botão envia PUT com `enabled`; a página volta com o aviso de sucesso.

    Irmão de <x-admin.maintenance-photos-toggle>, e igualmente não é <x-ui.switch>: a página pode ter
    mais de um destes (conta e oficina) e o switch lê old() pelo nome do campo.

    Props:
    - action: rota PUT (admin.users|workshops.vehicle-inspections). Obrigatória.
    - enabled: valor só deste escopo (InspectionAccess::isActiveFor).
    - subject: de quem é o interruptor, para o rótulo acessível ("a conta", "a oficina").
    - inherited: a conta já emite por outro escopo dela (texto, ex.: "pela oficina").
    - note: ressalva desta linha (ex.: oficina não aprovada, que ligar aqui não resolve).

    Ex.: <x-admin.vehicle-inspections-toggle :action="route('admin.workshops.vehicle-inspections', $workshop)" :enabled="$inspectionsFeature['workshop']" subject="a oficina vinculada" />
--}}
@props([
    'action' => null,
    'enabled' => false,
    'subject' => 'a conta',
    'inherited' => null,
    'note' => null,
])
@php
    \App\Support\UiProps::required('x-admin.vehicle-inspections-toggle', 'action', $action);

    $inspectionToggleLabel = 'Vistoria cautelar para '.$subject;
@endphp
<div {{ $attributes->class(['flex flex-wrap items-center justify-between gap-3']) }} data-slot="vehicle-inspections-toggle" data-enabled="{{ $enabled ? 'true' : 'false' }}">
    <div class="min-w-0 text-sm">
        <p class="flex flex-wrap items-center gap-2 font-medium text-foreground">
            <span>Vistoria cautelar</span>
            @if($enabled)
                <x-ui.badge variant="success" size="sm" icon="check-circle">Ligada</x-ui.badge>
            @elseif(filled($inherited))
                <x-ui.badge variant="info" size="sm">Ligada {{ $inherited }}</x-ui.badge>
            @else
                <x-ui.badge variant="neutral" size="sm">Desligada</x-ui.badge>
            @endif
        </p>
        <p class="mt-1 text-muted-foreground">Emitir laudo de vistoria cautelar, para {{ $subject }}. Os laudos já emitidos ficam no histórico mesmo desligada.</p>
        @if(filled($note))
            <p class="mt-1 text-xs text-muted-foreground">{{ $note }}</p>
        @endif
    </div>

    <form method="POST" action="{{ $action }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="enabled" value="{{ $enabled ? '0' : '1' }}">
        <x-ui.button
            type="submit"
            size="sm"
            :variant="$enabled ? 'secondary' : 'primary'"
            :aria-label="($enabled ? 'Desligar ' : 'Ligar ').$inspectionToggleLabel"
            :loading-label="$enabled ? 'Desligando…' : 'Ligando…'"
        >{{ $enabled ? 'Desligar' : 'Ligar' }}</x-ui.button>
    </form>
</div>
