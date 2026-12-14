{{--
    Aprovar / recusar o cadastro de uma oficina (App\Services\Workshop\WorkshopReview). Usado na
    coluna "Análise" de /admin/oficinas e no cartão "Oficina vinculada" de /admin/usuarios/{id}:
    as duas telas mostram a oficina em análise, então as duas decidem. Os controllers voltam com
    back(), e cada tela continua onde estava. Recebe $workshop por @include.

    O "Motivo" é <input> nativo com o error bag da oficina (WorkshopController::reviewBag), não
    <x-ui.input>: este lê old() e o bag padrão para todas as linhas da página, e a recusa que
    falhou voltaria com o texto e o erro em todas as oficinas em análise (views-admin.md).
--}}
@php
    $canApprove = $workshop->status !== \App\Enums\WorkshopStatus::Approved;
    $canReject = $workshop->status !== \App\Enums\WorkshopStatus::Rejected;
    $rejectBag = $errors->getBag(\App\Http\Controllers\Web\Admin\WorkshopController::reviewBag($workshop));
    $rejectFailed = $rejectBag->isNotEmpty();
    $rejectNotesId = 'oficina-'.$workshop->id.'-motivo-recusa';
    $rejectConfirm = $workshop->isApproved()
        ? 'A oficina perde o acesso à área da oficina e para de registrar e selar manutenções até ser aprovada de novo. A conta recebe o aviso por e-mail.'
        : 'A oficina continua sem acesso à área da oficina até ser aprovada. A conta recebe o aviso por e-mail.';
@endphp

@if($canApprove || $canReject)
    <div class="mt-3 flex flex-col items-start gap-2" data-slot="workshop-review-actions">
        @if($canApprove)
            <form method="POST" action="{{ route('admin.workshops.approve', $workshop) }}">
                @csrf
                <x-ui.button size="sm" type="submit" icon="check" loading-label="Aprovando…">Aprovar oficina</x-ui.button>
            </form>
        @endif

        @if($canReject)
            <form method="POST" action="{{ route('admin.workshops.reject', $workshop) }}" class="grid w-full gap-1"
                  data-confirm="{{ $rejectConfirm }}"
                  data-confirm-title="Recusar a oficina {{ $workshop->name }}?"
                  data-confirm-action-label="Recusar oficina"
                  data-confirm-variant="danger">
                @csrf
                <div class="flex w-full flex-wrap items-center gap-2">
                    <input type="text" name="review_notes" id="{{ $rejectNotesId }}" maxlength="1000" autocomplete="off"
                           placeholder="Motivo (opcional)" aria-label="Motivo da recusa da oficina {{ $workshop->name }}"
                           value="{{ $rejectFailed ? old('review_notes') : '' }}"
                           @if($rejectFailed) aria-invalid="true" aria-describedby="{{ $rejectNotesId }}-erro" @endif
                           class="form-input h-9 min-w-0 flex-1 text-base sm:text-sm aria-invalid:border-danger aria-invalid:focus:ring-danger/60">
                    <x-ui.button variant="secondary" size="sm" type="submit" loading-label="Recusando…">{{ $workshop->isApproved() ? 'Revogar aprovação' : 'Recusar' }}</x-ui.button>
                </div>
                @if($rejectFailed)
                    <p id="{{ $rejectNotesId }}-erro" class="text-xs text-danger">{{ $rejectBag->first('review_notes') }}</p>
                @endif
            </form>
        @endif
    </div>
@endif
