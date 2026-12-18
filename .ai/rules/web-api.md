---
paths:
  - 'app/Http/Controllers/{Web,Api}/AuthController.php'
---

# Web Api

## Login portals include oficina
Web and API login portals are admin, lojista, usuario, and oficina. Workshop users match oficina and redirect to workshop.dashboard. Dev accounts live in DevPortalUsersSeeder (local/testing only).

## Lojista signs up through a social provider, not through e-mail and password
The two sign-up paths differ on purpose, so do not "fix" one to match the other without deciding the product question first.

`RegisterRequest` (POST /api/v1/register and the web form) stays user-only: it rejects `user_type` of `garage` or `workshop` with "Public registration is only available for vehicle owners", and `AuthController::register` writes `user_type = 'user'` regardless of what was sent.

Native social login does create a store account: `App\Services\Auth\SocialSignIn` (shared by `Api\AuthController::loginWithGoogle/loginWithApple` and the web login) passes `userType: 'garage'` for the `lojista` portal, and `oficina` is refused for an account that does not exist yet. The `admin` portal never signs in through Google or Apple, account or not. So a lojista account is born verified by Google or Apple, which is the reason the asymmetry is acceptable — an e-mail nobody verified is a weaker basis for a store.

The app matches this: `LoginPortal.canRegister` is true only for `usuario`, so the lojista portal shows the social buttons and hides "Cadastre sua loja". Reactivating that button needs `RegisterRequest` to accept `garage` first, which reopens store verification and onboarding.

## Login social tem uma regra só, em `App\Services\Auth\SocialSignIn`
App e web entram por Google e Apple com a mesma decisão: `SocialSignIn::attempt()` recebe a identidade
já conferida pelo verificador (`VerifiedSocialIdentity::fromGoogle/fromApple`) e o portal, e devolve um
`SocialSignInResult` sem formato de resposta — o `Api\AuthController` o transforma no JSON de sempre
(frases em inglês que o app 1.x compara), a web em sessão e redirect. Não reescreva vínculo por e-mail,
criação de conta ou checagem de portal dentro de um controller: a divergência entre os dois canais é o
que fazia quem nasceu no app ficar sem entrada na web. As consultas por e-mail e portal moram em
`App\Services\Auth\PortalAccounts`, usadas também pelo login por senha da API.

O Painel admin **não entra por Google ou Apple**: `portal=admin` volta a recusa pelada (403 sem
`error_code`) mesmo com conta admin no e-mail. Na web, onde o admin é a mesma linha da conta de
proprietário (`is_admin`), `attempt(..., refuseAdminAccounts: true)` barra essa conta em qualquer
portal — senão o botão do Google em `/login/usuario` abriria `/admin` sem senha.

## Google e Apple na web: token no navegador, POST na mesma origem
`/login/{usuario|lojista|oficina}` mostram os botões oficiais (Google Identity Services e Sign in with
Apple JS, carregados por `resources/js/social-login.js` só onde há `[data-social-login]`). O token que
eles devolvem no navegador é postado pelo formulário da tela em `login.google` / `login.apple`, com CSRF
e `throttle:auth-web` (balde `oauth-web:<rota>|<ip>`), e conferido pelos mesmos verificadores do app.
**Não troque por redirect do Socialite**: o retorno da Apple é POST vindo de outro domínio, e o cookie
de sessão (SameSite=Lax) não iria junto — sem sessão não há nonce nem CSRF.

- Audiências: o Google usa o mesmo cliente Web do app (`services.google.web_client_id`, que já está em
  `token_audiences`); a Apple aceita o bundle id do app **e** o Services ID da web
  (`services.apple.web_client_id`). Sem Services ID e `web_redirect_uri`, o botão da Apple não aparece.
- Nonce da Apple: `showLogin` gera um cru por abertura da tela, guarda em `social_login.apple_nonce` e
  entrega só o hash à Apple; o POST faz `pull`, então vale uma tentativa.
- Sem rota para `admin` (o `whereIn` dá 404) e `refuseAdminAccounts: true`: conta `is_admin` não entra
  por Google ou Apple em nenhum portal.
- O CSP libera `accounts.google.com`, `appleid.cdn-apple.com` e `appleid.apple.com` **só** nessas três
  telas (`ContentSecurityPolicy::SOCIAL_LOGIN_ROUTES`).
- Oficina entra por Google/Apple se já existe; e-mail sem oficina recebe
  `AuthController::SOCIAL_NO_WORKSHOP_MESSAGE`, apontando o cadastro.
