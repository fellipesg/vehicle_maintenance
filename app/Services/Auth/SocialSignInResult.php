<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * Resultado do login social, sem formato de resposta: o app o transforma em JSON e token, a web em
 * sessão e redirect.
 */
final readonly class SocialSignInResult
{
    public const SIGNED_IN = 'signed_in';

    /** Conta existe, mas não neste portal; `email` diz de quem listar as áreas. */
    public const WRONG_PORTAL = 'wrong_portal';

    /** A Apple não mandou e-mail e não há conta já vinculada ao `sub`. */
    public const MISSING_EMAIL = 'missing_email';

    /** Duas requisições criaram a mesma conta ao mesmo tempo. */
    public const CONFLICT = 'conflict';

    /** Painel admin não entra por Google ou Apple, só por senha. */
    public const ADMIN_REQUIRES_PASSWORD = 'admin_requires_password';

    private function __construct(
        public string $status,
        public ?User $user = null,
        public bool $isNewUser = false,
        public ?string $email = null,
        public bool $caseInsensitiveEmail = false,
    ) {}

    public static function signedIn(User $user, bool $isNewUser): self
    {
        return new self(self::SIGNED_IN, $user, $isNewUser);
    }

    public static function wrongPortal(?string $email, bool $caseInsensitiveEmail): self
    {
        return new self(self::WRONG_PORTAL, email: $email, caseInsensitiveEmail: $caseInsensitiveEmail);
    }

    public static function missingEmail(): self
    {
        return new self(self::MISSING_EMAIL);
    }

    public static function conflict(): self
    {
        return new self(self::CONFLICT);
    }

    public static function adminRequiresPassword(): self
    {
        return new self(self::ADMIN_REQUIRES_PASSWORD);
    }

    public function succeeded(): bool
    {
        return $this->status === self::SIGNED_IN;
    }
}
