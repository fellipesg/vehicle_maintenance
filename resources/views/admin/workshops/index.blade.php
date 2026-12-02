@extends('layouts.admin')

@section('title', 'Oficinas')

@php
    use App\Enums\WorkshopStatus;
    use App\Http\Controllers\Web\Admin\WorkshopController;

    $adminBreadcrumbs = [['Cadastros'], ['Oficinas']];
    $formatCount = fn (int $count): string => number_format($count, 0, ',', '.');
    $hasSearch = $search !== '';
    $keptQuery = fn (array $overrides = []): array => array_filter(array_merge([
        'q' => $hasSearch ? $search : null,
        'filtro' => $filter,
        'localizacao' => $location !== '' ? $location : null,
        'ordenar' => request()->query('ordenar') ? $sort : null,
        'direcao' => request()->query('direcao') ? $direction : null,
    ], $overrides), fn (mixed $value): bool => $value !== null && $value !== '');
    $locationOptions = collect(WorkshopController::LOCATIONS)
        ->map(fn (string $locationLabel, string $locationValue): array => [
            'value' => $locationValue,
            'label' => $locationLabel,
            'count' => $locationCounts[$locationValue] ?? 0,
            'href' => route('admin.workshops.index', $keptQuery(['localizacao' => $locationValue, 'page' => null])),
        ])
        ->values()
        ->all();
    $statusTabs = [
        ['value' => WorkshopStatus::Pending->value, 'label' => 'Em análise', 'count' => $counts[WorkshopStatus::Pending->value], 'href' => route('admin.workshops.index', $keptQuery(['filtro' => WorkshopStatus::Pending->value, 'page' => null]))],
        ['value' => WorkshopStatus::Approved->value, 'label' => 'Aprovadas', 'count' => $counts[WorkshopStatus::Approved->value], 'href' => route('admin.workshops.index', $keptQuery(['filtro' => WorkshopStatus::Approved->value, 'page' => null]))],
        ['value' => WorkshopStatus::Rejected->value, 'label' => 'Recusadas', 'count' => $counts[WorkshopStatus::Rejected->value], 'href' => route('admin.workshops.index', $keptQuery(['filtro' => WorkshopStatus::Rejected->value, 'page' => null]))],
        ['value' => 'todas', 'label' => 'Todas', 'href' => route('admin.workshops.index', $keptQuery(['filtro' => 'todas', 'page' => null]))],
    ];
    $emptyTitle = match (true) {
        $hasSearch => 'Nenhuma oficina para “'.$search.'”',
        $location === 'sem-coordenadas' => 'Todas as oficinas estão no mapa',
        $location === 'no-mapa' => 'Nenhuma oficina no mapa ainda',
        default => 'Nenhuma oficina cadastrada',
    };
@endphp

@section('content')
    <x-ui.page-header title="Oficinas" description="Uma oficina escreve no histórico permanente de um chassi com o Selo da oficina, move o hodômetro do veículo e manda convite para terceiros. Confira o CNPJ no registro público antes de liberar.">
        <x-slot:actions>
            <x-admin.view-switch :list="route('admin.workshops.index')" :map="route('admin.maps.workshops')" current="list" label="Visualização das oficinas" />
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.segmented label="Filtrar oficinas pela análise" :options="$statusTabs" :value="$filter" class="mb-4" />

    <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between" data-slot="admin-workshops-toolbar">
        <x-ui.segmented label="Filtrar oficinas por localização" :options="$locationOptions" :value="$location" />

        <form method="GET" action="{{ route('admin.workshops.index') }}" role="search" aria-label="Buscar oficinas" class="flex w-full gap-2 lg:w-auto" data-submit-busy="off">
            @foreach($keptQuery(['q' => null, 'page' => null]) as $queryKey => $queryValue)
                <input type="hidden" name="{{ $queryKey }}" value="{{ $queryValue }}">
            @endforeach
            <label for="admin-workshop-search" class="sr-only">Buscar por nome ou cidade</label>
            <x-ui.input
                type="search"
                id="admin-workshop-search"
                name="q"
                :value="$search"
                placeholder="Nome ou cidade"
                leading-icon="magnifying-glass"
                autocomplete="off"
                class="min-w-0 flex-1 lg:w-72"
            />
            <x-ui.button type="submit" variant="secondary">Buscar</x-ui.button>
        </form>
    </div>

    <p class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground" data-admin-workshops-summary>
        <span>
            @if($hasSearch)
                {{ $formatCount($workshops->total()) }} {{ $workshops->total() === 1 ? 'resultado' : 'resultados' }} para
                <span class="font-medium text-foreground">“{{ $search }}”</span>
            @else
                {{ $formatCount($workshops->total()) }} {{ $workshops->total() === 1 ? 'oficina' : 'oficinas' }}
            @endif
        </span>
        @if($hasSearch)
            <x-ui.link :href="route('admin.workshops.index', $keptQuery(['q' => null, 'page' => null]))" icon="x-mark">Limpar busca</x-ui.link>
        @endif
    </p>

    <x-ui.table caption="Oficinas cadastradas" stack :sort="$sort" :direction="$direction">
        <x-slot:head>
            <tr>
                <th class="min-w-56" data-sort="nome">Oficina</th>
                <th class="min-w-56">Análise</th>
                <th class="min-w-60" data-sort="cidade">Endereço</th>
                <th class="text-right" data-sort="selos" data-sort-default="desc">Com selo</th>
                <th>Localização</th>
                <th class="min-w-32">Recursos</th>
                <th class="text-right"><span class="sr-only">Ações</span></th>
            </tr>
        </x-slot:head>

        @foreach($workshops as $workshop)
            @php
                $workshopCity = collect([$workshop->city, $workshop->state])->filter(fn ($part) => filled($part))->implode('/');
                $workshopStreet = collect([$workshop->street, $workshop->number])->filter(fn ($part) => filled($part))->implode(', ');
                $workshopAddress = collect([$workshopStreet, $workshop->neighborhood])->filter(fn ($part) => filled($part))->implode(' — ');
                $workshopIsOnMap = filled($workshop->latitude) && filled($workshop->longitude);
                $workshopIssuesInspections = \App\Support\Inspection\InspectionAccess::isActiveFor($workshop);
            @endphp
            <tr data-workshop-row="{{ $workshop->id }}">
                <th scope="row" class="font-medium">
                    @if($workshop->user_id)
                        <x-ui.link :href="route('admin.users.show', $workshop->user_id)">{{ $workshop->name }}</x-ui.link>
                    @else
                        {{ $workshop->name }}
                    @endif
                    @if($workshopCity !== '')
                        <span class="block text-xs font-normal text-muted-foreground">{{ $workshopCity }}</span>
                    @endif
                </th>
                <td data-slot="workshop-review">
                    <x-ui.badge :variant="$workshop->status->badgeVariant()">{{ $workshop->status->label() }}</x-ui.badge>
                    <span class="mt-1 block text-xs text-muted-foreground">
                        CNPJ: <span class="tabular-nums text-foreground">{{ $workshop->displayDocument() ?? 'não informado' }}</span>
                    </span>
                    @if($workshop->reviewed_at)
                        <span class="block text-xs text-muted-foreground">
                            {{ $workshop->reviewed_at->format('d/m/Y H:i') }}@if($workshop->reviewer) · {{ $workshop->reviewer->name }}@endif
                        </span>
                    @endif
                    @if(filled($workshop->review_notes))
                        <span class="block text-xs text-muted-foreground">{{ $workshop->review_notes }}</span>
                    @endif
                    @unless($workshop->isApproved())
                        @include('admin.workshops._review-actions', ['workshop' => $workshop])
                    @endunless
                </td>
                <td class="text-muted-foreground">{{ $workshopAddress !== '' ? $workshopAddress : '—' }}</td>
                <td class="text-right">{{ $formatCount((int) $workshop->sealed_maintenances_count) }}</td>
                <td>
                    @if($workshopIsOnMap)
                        <x-ui.badge variant="success" icon="map-pin">No mapa</x-ui.badge>
                    @else
                        <x-ui.badge variant="warning" icon="exclamation-triangle">Sem coordenadas</x-ui.badge>
                    @endif
                </td>
                <td>
                    <span class="block" data-slot="maintenance-photos-status">
                        @if(\App\Support\Maintenance\MaintenancePhotoAccess::isActiveFor($workshop))
                            <x-ui.badge variant="success" icon="photo">Fotos ligadas</x-ui.badge>
                        @else
                            <x-ui.badge variant="neutral">Fotos desligadas</x-ui.badge>
                        @endif
                    </span>
                    {{-- A vistoria cautelar é ligada oficina por oficina, e é esta lista que mostra quem já emite. --}}
                    <span class="mt-1 block" data-slot="vehicle-inspections-status" data-enabled="{{ $workshopIssuesInspections ? 'true' : 'false' }}">
                        @if($workshopIssuesInspections)
                            <x-ui.badge variant="success" icon="clipboard-document">Vistoria ligada</x-ui.badge>
                        @else
                            <x-ui.badge variant="neutral">Vistoria desligada</x-ui.badge>
                        @endif
                    </span>
                </td>
                <td class="text-right">
                    <x-admin.row-actions :label="'Ações para a oficina '.$workshop->name" :id="'oficina-'.$workshop->id.'-acoes'">
                        @if($workshop->user_id)
                            <x-ui.dropdown-item :href="route('admin.users.show', $workshop->user_id)" icon="user-circle">Abrir cadastro</x-ui.dropdown-item>
                        @endif
                        <x-ui.dropdown-item :href="route('admin.maintenances.index', ['oficina' => $workshop->id])" icon="wrench-screwdriver">Ver manutenções</x-ui.dropdown-item>
                        {{--
                            O interruptor da flag, na lista de quem emite. Desligar não apaga laudo: tira a
                            emissão de novos. O `enabled` vai na própria URL porque <x-ui.dropdown-item>
                            desenha só o botão de envio — campo escondido dentro de <button> é inválido e não
                            seria enviado. O token e o método PUT continuam vindo do próprio componente.
                        --}}
                        <x-ui.dropdown-item
                            :action="route('admin.workshops.vehicle-inspections', [$workshop, 'enabled' => $workshopIssuesInspections ? '0' : '1'])"
                            method="PUT"
                            icon="clipboard-document"
                            :data-enabled="$workshopIssuesInspections ? 'true' : 'false'"
                            data-slot="vehicle-inspections-action"
                        >{{ $workshopIssuesInspections ? 'Desligar vistoria cautelar' : 'Ligar vistoria cautelar' }}</x-ui.dropdown-item>
                        @if($workshopIsOnMap)
                            <x-ui.dropdown-item :href="route('admin.maps.workshops')" icon="map">Ver no mapa</x-ui.dropdown-item>
                        @endif
                        @if($workshop->isApproved())
                            {{-- Aprovada sai da coluna "Análise", mas a revogação continua aqui: oficina sem conta (user_id nulo) não tem outra tela. --}}
                            <x-ui.dropdown-item separator />
                            <x-ui.dropdown-item
                                :action="route('admin.workshops.reject', $workshop)"
                                icon="x-mark"
                                variant="danger"
                                data-confirm="A oficina perde o acesso à área da oficina e para de registrar e selar manutenções até ser aprovada de novo. A conta recebe o aviso por e-mail."
                                :data-confirm-title="'Revogar a aprovação de '.$workshop->name.'?'"
                                data-confirm-action-label="Revogar aprovação"
                                data-confirm-variant="danger"
                            >Revogar aprovação</x-ui.dropdown-item>
                        @endif
                    </x-admin.row-actions>
                </td>
            </tr>
        @endforeach

        <x-slot:empty>
            @if($hasSearch || $location !== '')
                <x-ui.empty-state
                    :icon="$location === 'sem-coordenadas' && ! $hasSearch ? 'check-circle' : 'magnifying-glass'"
                    :title="$emptyTitle"
                    :description="$hasSearch ? 'Confira o nome ou a cidade e busque de novo.' : 'Mostre todas as oficinas para ver o restante.'"
                    variant="plain"
                    size="sm"
                    heading-level="p"
                >
                    <x-slot:actions>
                        <x-ui.button variant="secondary" :href="route('admin.workshops.index')">{{ $hasSearch ? 'Limpar busca' : 'Mostrar todas' }}</x-ui.button>
                    </x-slot:actions>
                </x-ui.empty-state>
            @else
                <x-ui.empty-state
                    icon="building-storefront"
                    title="Nenhuma oficina cadastrada"
                    description="As oficinas aparecem aqui quando uma conta de oficina completa o cadastro."
                    variant="plain"
                    size="sm"
                    heading-level="p"
                />
            @endif
        </x-slot:empty>
    </x-ui.table>

    <div class="mt-4">{{ $workshops->links() }}</div>
@endsection
