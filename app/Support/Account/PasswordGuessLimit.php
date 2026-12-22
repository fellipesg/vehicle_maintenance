<?php

namespace App\Support\Account;

use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Teto de senhas erradas por e-mail, somando todos os IPs e todas as telas que conferem a senha de
 * quem ainda não entrou: login web, login da API e os cadastros que pedem a senha da conta existente
 * (App\Rules\MatchesIdentityPassword).
 *
 * Os limiters `auth`, `auth-web` e `signup` têm o IP na chave: quem troca de IP ganha cota nova, e
 * quem insiste devagar nunca os alcança. Este é o que segura os dois casos.
 *
 * Só senha errada gasta a cota. A chave é o e-mail digitado, exista ou não a conta, para o bloqueio
 * não revelar quem tem cadastro.
 */
class PasswordGuessLimit
{
    public const MAX_WRONG_PASSWORDS = 20;

    public const WINDOW_IN_SECONDS = 3600;

    /**
     * Confere a senha gastando a cota do e-mail; devolve null quando ela acabou, sem conferir nada
     * (nem a senha certa passa, senão o bloqueio não impediria a adivinhação).
     *
     * A tentativa é contada antes da conferência e devolvida se a senha estava certa. Contar só
     * depois deixaria pedidos simultâneos passarem todos pelo teto.
     *
     * @param  Closure(): bool  $passwordMatches
     */
    public static function check(string $email, Closure $passwordMatches): ?bool
    {
        $key = self::key($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_WRONG_PASSWORDS)
            || RateLimiter::hit($key, self::WINDOW_IN_SECONDS) > self::MAX_WRONG_PASSWORDS) {
            return null;
        }

        if (! $passwordMatches()) {
            return false;
        }

        RateLimiter::decrement($key, self::WINDOW_IN_SECONDS);

        return true;
    }

    /**
     * Senha trocada: os erros contra a antiga não dizem nada sobre a nova, e quem redefiniu pelo
     * link do e-mail precisa conseguir entrar.
     */
    public static function clear(string $email): void
    {
        RateLimiter::clear(self::key($email));
    }

    public static function secondsUntilRetry(string $email): int
    {
        return max(1, RateLimiter::availableIn(self::key($email)));
    }

    public static function message(string $email): string
    {
        $minutes = (int) ceil(self::secondsUntilRetry($email) / 60);

        return trans_choice('auth.too_many_wrong_passwords', $minutes, ['minutes' => $minutes]);
    }

    private static function key(string $email): string
    {
        return 'wrong-password|'.hash('sha256', Str::lower(trim($email)));
    }
}
