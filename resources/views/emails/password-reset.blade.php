<x-mail::message>
# {{ $firstName !== '' ? "Olá, {$firstName}!" : 'Olá!' }}

@if($createsPassword)
Recebemos um pedido para criar uma senha na sua conta da RevisaLog. Com ela você também entra por e-mail e senha, no site e no app. O Google e a Apple continuam funcionando.
@else
Recebemos um pedido para redefinir a senha da sua conta na RevisaLog. Para criar uma senha nova, use o botão abaixo.
@endif

<x-mail::button :url="$resetUrl">
{{ $createsPassword ? 'Criar senha' : 'Criar nova senha' }}
</x-mail::button>

O link vale por {{ $expiresInMinutes }} minutos e só pode ser usado uma vez.

Se não foi você que pediu, ignore este e-mail: {{ $createsPassword ? 'nada muda na sua conta' : 'sua senha continua a mesma' }}.

{{ $salutation }}

<x-slot:subcopy>
Se o botão não funcionar, copie e cole este endereço no navegador: <span class="break-all">[{{ $resetUrl }}]({{ $resetUrl }})</span>
</x-slot:subcopy>
</x-mail::message>
