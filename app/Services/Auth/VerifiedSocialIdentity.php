<?php

namespace App\Services\Auth;

/**
 * O que o Google ou a Apple garantiram sobre a pessoa, já conferido pelo verificador do token.
 *
 * `matchEmailCaseInsensitively` existe porque os dois caminhos nasceram diferentes e o contrato com
 * o app foi preservado: o Google vincula por e-mail ignorando maiúsculas (o Gmail não as distingue),
 * a Apple compara o endereço como chegou.
 */
final readonly class VerifiedSocialIdentity
{
    public function __construct(
        public string $provider,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
        public bool $matchEmailCaseInsensitively,
    ) {}

    public static function fromGoogle(GoogleIdentity $identity): self
    {
        // O GoogleIdTokenVerifier só aceita token com email_verified.
        return new self('google', $identity->subject, $identity->email, true, $identity->name, true);
    }

    public static function fromApple(AppleIdentity $identity, ?string $name): self
    {
        return new self('apple', $identity->subject, $identity->email, $identity->emailVerified, $name, false);
    }
}
