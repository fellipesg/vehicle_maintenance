/**
 * "Continuar com o Google" e "Continuar com a Apple" nas telas de login (auth._social-login).
 *
 * Os botões são os oficiais: o Google Identity Services e o Sign in with Apple JS são carregados
 * só onde a tela tem [data-social-login], e o token que eles devolvem no navegador é postado pelo
 * formulário escondido da própria tela (mesma origem, com CSRF). Nada de redirect para fora: o
 * retorno por POST de outro domínio chegaria sem o cookie de sessão.
 *
 * Script injetado por um script com nonce herda a confiança do 'strict-dynamic' do CSP; os hosts
 * estão liberados só nas telas de login (App\Support\Security\ContentSecurityPolicy).
 */

const GOOGLE_SCRIPT = 'https://accounts.google.com/gsi/client';
const APPLE_SCRIPT = 'https://appleid.cdn-apple.com/appleauth/static/jsapi/appleid/1/pt_BR/appleid.auth.js';
const UNAVAILABLE_MESSAGE = 'Não foi possível carregar o login com :provider. Recarregue a página ou entre com e-mail e senha.';

/** @type {Map<string, Promise<void>>} */
const loadedScripts = new Map();

function loadScript(src) {
    if (!loadedScripts.has(src)) {
        loadedScripts.set(src, new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => {
                loadedScripts.delete(src);
                reject(new Error(`Falha ao carregar ${src}`));
            };
            document.head.appendChild(script);
        }));
    }

    return loadedScripts.get(src);
}

function showError(container, message) {
    const error = container.querySelector('[data-social-login-error]');

    if (!error) {
        return;
    }

    error.textContent = message;
    error.classList.remove('hidden');
}

function submitWith(form, values) {
    Object.entries(values).forEach(([name, value]) => {
        const input = form.querySelector(`input[name="${name}"]`);

        if (input) {
            input.value = value ?? '';
        }
    });

    form.submit();
}

async function initGoogle(container, form) {
    const button = form.querySelector('[data-social-login-google-button]');

    try {
        await loadScript(GOOGLE_SCRIPT);
    } catch {
        showError(container, UNAVAILABLE_MESSAGE.replace(':provider', 'o Google'));

        return;
    }

    window.google.accounts.id.initialize({
        client_id: form.dataset.clientId,
        ux_mode: 'popup',
        context: 'signin',
        callback: (response) => submitWith(form, { credential: response.credential }),
    });

    window.google.accounts.id.renderButton(button, {
        type: 'standard',
        theme: 'outline',
        size: 'large',
        text: 'continue_with',
        shape: 'rectangular',
        logo_alignment: 'center',
        locale: 'pt-BR',
        width: Math.min(400, Math.max(200, Math.floor(form.getBoundingClientRect().width))),
    });
}

function appleName(user) {
    const name = user?.name;

    if (!name) {
        return '';
    }

    return [name.firstName, name.lastName].filter(Boolean).join(' ');
}

async function initApple(container, form) {
    try {
        await loadScript(APPLE_SCRIPT);
    } catch {
        showError(container, UNAVAILABLE_MESSAGE.replace(':provider', 'a Apple'));

        return;
    }

    window.AppleID.auth.init({
        clientId: form.dataset.clientId,
        scope: 'name email',
        redirectURI: form.dataset.redirectUri,
        nonce: form.dataset.nonce,
        usePopup: true,
    });

    // Com usePopup, o botão oficial (#appleid-signin) avisa o resultado por estes dois eventos.
    document.addEventListener('AppleIDSignInOnSuccess', (event) => {
        const { authorization, user } = event.detail ?? {};

        if (authorization?.id_token) {
            submitWith(form, { id_token: authorization.id_token, name: appleName(user) });
        }
    });

    document.addEventListener('AppleIDSignInOnFailure', (event) => {
        // Fechar o popup não é erro: a pessoa só desistiu.
        if (event.detail?.error === 'popup_closed_by_user') {
            return;
        }

        showError(container, 'Não foi possível entrar com a Apple. Tente novamente.');
    });
}

export function initSocialLogin(root = document) {
    root.querySelectorAll('[data-social-login]').forEach((container) => {
        if (container.dataset.socialLoginReady === 'true') {
            return;
        }

        container.dataset.socialLoginReady = 'true';

        const googleForm = container.querySelector('[data-social-login-google]');
        const appleForm = container.querySelector('[data-social-login-apple]');

        if (googleForm) {
            initGoogle(container, googleForm);
        }

        if (appleForm) {
            initApple(container, appleForm);
        }
    });
}
