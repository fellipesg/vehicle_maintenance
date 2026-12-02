---
paths:
  - 'app/Features/**,app/Support/Maintenance/MaintenancePhotoAccess.php,app/Support/Inspection/InspectionAccess.php,app/Http/Controllers/Web/Admin/MaintenancePhotosFeatureController.php,app/Http/Controllers/Web/Admin/VehicleInspectionsFeatureController.php,app/Http/Requests/Web/Admin/**,resources/views/components/admin/maintenance-photos-toggle.blade.php,resources/views/components/admin/vehicle-inspections-toggle.blade.php,config/pennant.php,app/Http/Controllers/Web/Workshop/DashboardController.php,app/Support/Maintenance/WorkshopMaintenanceFilters.php'
---

# Feature flags (Pennant)

## Pennant é o mecanismo das funcionalidades ligadas por conta
Funcionalidade que o admin liga conta a conta é uma classe em `app/Features` (laravel/pennant, driver `database`, tabela `features`), com `resolve()` devolvendo `false`: **desligada por padrão**, ninguém ganha por existir. Não usamos LaunchDarkly. A próxima flag segue o mesmo caminho: classe em `app/Features`, uma classe de acesso em `app/Support` que responde "esta conta tem?" num lugar só, rota admin com FormRequest e o resto do código perguntando à classe de acesso, nunca ao Pennant direto. Em teste, `Feature::for($escopo)->activate(Classe::class)`; os testes que exercitam o recurso em si, e não a liberação, chamam `enableMaintenancePhotosForEveryone()` (tests/TestCase.php) no setUp.

## Fotos das manutenções (App\Features\MaintenancePhotos)
Envio, visualização e fotos no PDF do histórico. O admin liga em um destes escopos, e a conta tem o recurso se **qualquer um** estiver ligado: o próprio usuário, a oficina dele (`Workshop`) ou a loja dele (`Garage`). Oficina e loja têm uma linha por conta (`user_id`), então ligar a oficina equivale a ligar a conta; os três escopos existem para o admin usar a tela que preferir e para o dia em que oficina ou loja tiver mais de um usuário. `App\Support\Maintenance\MaintenancePhotoAccess::allows(?User)` é a única resposta (visitante = não). Policy, resources, telas, PDF e API perguntam a ela; `isActiveFor($model)` é o valor de um escopo só (o que a tela admin mostra), `set()` grava e `preload()` evita uma consulta por linha nas listas do admin.

O Pennant grava a linha `features` (nome `maintenance-photos`, escopo `Model|id`) na primeira consulta, com `false`. Desligar não apaga foto nenhuma: elas ficam guardadas e voltam quando o recurso for religado. Quem mudou fica no log (`admin_id`, `scope_type`, `scope_id`, `enabled`); a tabela guarda só o estado atual.

Admin: `PUT admin/usuarios/{user}|oficinas/{workshop}|lojas/{garage}/fotos-manutencao` (`MaintenancePhotosFeatureController`, `UpdateMaintenancePhotosFeatureRequest`, `enabled` booleano, só `is_admin`). Interruptor `<x-admin.maintenance-photos-toggle>` no detalhe do usuário (conta, oficina e loja vinculadas) e nos cartões de loja; selo "Fotos" na lista de usuários e coluna na de oficinas. Onde o recurso é aplicado: ver `policies.md`, `api.md`, `pdfs.md` e `views.md`. A busca pública por placa e o cartão público de procedência são exceção documentada e seguem mostrando as fotos públicas (veículo, depois), com ou sem o recurso.

## Vistoria cautelar (App\Features\VehicleInspections)
Emitir laudo de vistoria cautelar. O admin liga em **dois** escopos, e a conta emite se qualquer um
estiver ligado: o próprio usuário e a oficina dele. Loja não entra — o lojista é quem *lê* o laudo na
hora de comprar, e deixá-lo atestar o carro que ele mesmo vende é o conflito de interesse que o laudo
existe para resolver. `App\Support\Inspection\InspectionAccess` é a única resposta
(`allowsIssuing` sem veículo, `allowsIssuingAbout` com, que soma a independência do emissor).

A flag é **metade** da liberação: `VehicleInspectionPolicy::create` também exige oficina **aprovada**.
Ligar numa oficina em análise não dá erro e não libera nada, então o interruptor da ficha avisa.

Admin: `PUT admin/usuarios/{user}|oficinas/{workshop}/vistoria-cautelar`
(`VehicleInspectionsFeatureController`, `UpdateVehicleInspectionsFeatureRequest`, `enabled` booleano,
só `is_admin`), interruptor `<x-admin.vehicle-inspections-toggle>` na ficha da conta de oficina (conta
e oficina vinculada), selo e ação na lista de oficinas (coluna "Recursos" e o item do menu da linha,
com o `enabled` na própria URL porque `x-ui.dropdown-item` só desenha o botão de envio). Quem mudou
fica no log, como nas fotos.

**Conta que não é de oficina é recusada de propósito** (`NOT_A_WORKSHOP_MESSAGE`): o escopo do usuário
existe, mas ligá-lo num proprietário ou num lojista não libera nada hoje e deixaria uma permissão
latente, pronta para valer no dia em que a conta virasse oficina, sem ninguém lembrar de onde veio. A
ficha dessas contas também não mostra o interruptor.

Desligar **não** apaga laudo: os emitidos continuam no histórico, na ficha, no PDF e em
`/laudo/{código}`. O que sai é a emissão de novos (e o item "Vistorias" do menu da oficina).

Esta tela existe porque a funcionalidade inteira ficou publicada e apagada: a flag nasce desligada e,
sem interruptor, acender a primeira oficina exigia `tinker` no servidor. Recurso novo sem a alavanca
no admin é recurso que ninguém usa — e a lista de vistorias do admin, que antes só dizia "nenhuma
vistoria emitida", agora aponta onde se liga.

## Sem o recurso, a tela não oferece o que ele não deixa fazer
Esconder o envio não basta: a oferta tem de sair junto. O formulário da OS da oficina já confere
`MaintenancePhotoAccess::allows(auth()->user())` antes de desenhar qualquer campo de foto
(`partials/workshop-maintenance-form.blade.php`), mas o Início e a lista de OS não conferiam nada —
medido, com o recurso desligado (o padrão) o Início mostrava "1 OS sem fotos de depois", a descrição
"A foto do resultado é a prova que o cliente vê na ficha do veículo." e o botão "Ver OS sem fotos", e
o select "Anexos" ainda oferecia "Sem fotos de depois". A oficina clicava, chegava à OS filtrada e não
tinha o que anexar: beco sem saída na tela principal, para a maioria das contas.

Agora a pendência sai de `DashboardController::pendingItems` e a opção sai de
`WorkshopMaintenanceFilters::attachmentOptions(?User)`, as duas pela mesma pergunta. A chave
`sem-fotos-depois` continua aceita em `fromRequest()` de propósito: quem a digitar na URL só filtra, e
recusar ali não protegeria nada. Ao acrescentar recurso novo, varra também os lugares que *sugerem* a
ação — pendência, filtro, dica, item de menu —, não só o que a executa.
`tests/Feature/Workshop/WorkshopDashboardPhotoPendencyTest.php` guarda as duas direções.
