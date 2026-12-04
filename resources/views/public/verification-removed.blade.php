@extends('layouts.app')

@section('title', 'Código removido')

{{--
    A conferência de um código cujo registro a equipe tirou de circulação. Responde **410 Gone**, não
    404: o 404 desta página quer dizer "nunca existiu", e quem está com o documento na mão lê isso
    como "o documento é falso" ou "este site não confere nada". O código existiu, e dizer isso é o que
    mantém a conferência confiável (.ai/rules/public-lookup.md).

    O que a página mostra é só que o código existiu e o mês em que saiu do ar. Nada do documento: sem
    placa, sem chassi, sem veredito, sem o nome do emissor e sem o motivo escrito pela equipe. Quem
    digitou o código já tem o documento, então a página não lhe conta nada de novo — ela só deixa de
    fingir que o documento nunca foi emitido.

    Variáveis: $typedCode (o código digitado) e $removedAt (quando saiu do ar; só o mês é exibido).
--}}
@push('head')
    <meta name="robots" content="noindex">
@endpush

@section('content')
<x-ui.container size="sm" padded>
    <x-ui.page-header
        eyebrow="Verificação pública RevisaLog"
        title="Código removido"
        :description="'Este código existiu e o registro foi removido pela equipe do RevisaLog em '.\App\Support\DisplayTime::local($removedAt)->format('m/Y').'. O conteúdo do documento não é mais exibido aqui.'"
    />

    <div class="space-y-6">
        <x-ui.card as="section" title="Por que um registro é removido" heading-level="h2">
            <p class="text-sm text-muted-foreground">
                A remoção é decidida pela equipe, com responsável registrado, em três situações:
            </p>
            {{-- As três vêm do enum, não daqui: o que a equipe escolhe no admin é o que esta página explica. --}}
            <ul role="list" class="mt-2 list-disc space-y-2 pl-5 text-sm text-muted-foreground">
                @foreach(\App\Enums\SuppressionCategory::cases() as $category)
                    <li><strong class="font-medium text-foreground">{{ $category->label() }}:</strong> {{ $category->hint() }}</li>
                @endforeach
            </ul>
            <p class="mt-3 text-sm text-muted-foreground">
                Qual delas se aplica a este código não é informação pública. O proprietário do veículo e a empresa que emitiu o documento continuam vendo o caso.
            </p>
            <p class="mt-3 text-sm text-muted-foreground">
                As regras completas — quem decide, a pedido de quem, o que fica gravado e quantos registros saíram nos últimos 12 meses — estão na
                <x-ui.link :href="route('legal.removals')" variant="inline">Política de remoção de registros</x-ui.link>.
            </p>
            <x-slot:footer class="border-t border-border pt-4">
                <x-ui.button variant="secondary" icon="chat-bubble-left-right" :href="route('contact.show', ['assunto' => 'support'])">Falar com o suporte</x-ui.button>
                <x-ui.button variant="ghost" icon="home" :href="route('home')">Voltar ao início</x-ui.button>
            </x-slot:footer>
        </x-ui.card>

        <x-ui.card as="section" title="Conferir outro código" heading-level="h2">
            @include('public._verification-code-form', [
                'typedCode' => '',
                'codeError' => null,
                'autofocus' => false,
            ])
        </x-ui.card>
    </div>
</x-ui.container>
@endsection
