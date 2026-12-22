{{--
    Botões "Continuar com o Google" e "Continuar com a Apple" das telas de login de proprietário,
    lojista e oficina (o Painel admin entra só por senha).

    Variável: $socialLogin (AuthController::socialLoginConfig), com google e apple — cada um null
    quando não está configurado.

    Os dois botões são os oficiais, desenhados pelos scripts do Google (Identity Services) e da Apple
    (Sign in with Apple JS), que resources/js/social-login.js carrega só nesta tela. O token chega
    no navegador e é postado pelo formulário escondido, na mesma origem e com CSRF; erro de volta do
    servidor aparece no topo do formulário de senha ('credentials').
--}}
<div class="space-y-3" data-social-login>
    @if($socialLogin['google'])
        <form method="POST" action="{{ $socialLogin['google']['url'] }}" data-social-login-google data-client-id="{{ $socialLogin['google']['client_id'] }}" data-submit-busy="off">
            @csrf
            <input type="hidden" name="credential" value="">
            <div class="flex min-h-11 justify-center" data-social-login-google-button></div>
        </form>
    @endif

    @if($socialLogin['apple'])
        <form method="POST" action="{{ $socialLogin['apple']['url'] }}" data-social-login-apple data-client-id="{{ $socialLogin['apple']['client_id'] }}" data-redirect-uri="{{ $socialLogin['apple']['redirect_uri'] }}" data-nonce="{{ $socialLogin['apple']['nonce'] }}" data-submit-busy="off">
            @csrf
            <input type="hidden" name="id_token" value="">
            <input type="hidden" name="name" value="">
            <div id="appleid-signin" class="mx-auto h-10 w-full max-w-[400px] cursor-pointer" data-color="black" data-border="false" data-type="continue" data-border-radius="8" data-social-login-apple-button></div>
        </form>
    @endif

    <p class="hidden text-sm text-danger" role="alert" data-social-login-error></p>
</div>

<div class="my-6 flex items-center gap-3 text-sm text-muted-foreground" aria-hidden="true">
    <span class="h-px flex-1 bg-border"></span>
    ou com e-mail e senha
    <span class="h-px flex-1 bg-border"></span>
</div>
