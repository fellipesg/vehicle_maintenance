---
paths:
  - 'app/Http/Controllers/Web/Admin/**'
---

# Admin

## Admin web fleet scope
Admin web list endpoints (vehicles, maintenances, workshops) must not scope by tenant or current owner; they show platform-wide data. Maps expose only id, name, lat, lng, city, and a short label in JSON—no email, document, or phone in browser payloads.

## One error bag per form on pages with dialogs
When a page has more than one form for the same fields (Nova marca/Editar marca, categories, models), validate with $request->validateWithBag(self::CREATE_BAG | updateBag($model), ...) so the error and old input come back only in the dialog that was sent (see views-admin.md).

## Recursos por conta: interruptores no admin
Liga/desliga de recurso por conta são dois controllers irmãos, com a mesma forma: um PUT por escopo,
um FormRequest só de `enabled` (e só `is_admin`), log de quem mudou e `back()` com aviso. Valores
lidos pela classe de acesso do recurso (`isActiveFor` / `preload`, nada de uma consulta por linha);
ver features.md.

- Fotos das manutenções: `MaintenancePhotosFeatureController`, três escopos (usuário, oficina, loja).
- Vistoria cautelar: `VehicleInspectionsFeatureController`, **dois** escopos (usuário e oficina), e
  conta que não é de oficina é recusada — ligar ali não libera nada e deixaria permissão latente.

Recurso novo sem interruptor aqui é recurso que fica publicado e apagado: a vistoria cautelar nasceu
assim — inteira no ar, ligável só por `tinker` —, e foi esta tela que a acendeu.

## OS contestada tem filtro, pendência e é aqui que se esconde
`admin.maintenances.index?contestadas=1` filtra o que o proprietário contestou
(`owner_disputed_at`, ver models.md) e aparece como chip removível junto dos outros filtros de
contexto. O caminho até lá é o cartão de Pendências da visão geral ("OS contestadas").

A contestação **não** tira a OS da consulta pública — ela só marca. Quem tira é a equipe, e só por
aqui: `POST admin/manutencoes/{maintenance}/ocultar` (motivo opcional) e `.../publicar`, via
`App\Services\Maintenance\MaintenancePublicVisibilityService`, que grava `hidden_by_user_id` e
`hidden_reason` e **recalcula o hodômetro**: ocultar tira o registro de circulação com número e tudo
(ver models.md, "Hodômetro"), senão o km de uma OS que ninguém mais vê seguiria público e seguiria
recusando OS nova abaixo dele. Suprimir um registro é tirar de circulação o ativo do produto: tem que ter nome e
motivo. Use para fraude confirmada e erro de chassi, não para acalmar um proprietário incomodado — é
exatamente por isso que a alavanca saiu da mão dele.

Nos **dois** formulários de supressão (OS e laudo) a **categoria** do motivo é obrigatória e o texto
livre não: `hidden_reason_category`, de `App\Enums\SuppressionCategory`, validada com
`Rule::enum(...)` e oferecida como `<x-ui.select>` na própria linha da tabela. É a única coisa da
supressão que o código consegue perguntar depois (ver .ai/rules/models.md); supressão gravada sem ela
não pode ser classificada mais tarde sem adivinhar o que a pessoa quis dizer. A categoria aparece na
linha do registro e na trilha, e some do estado quando a equipe devolve.

E tem **histórico**: cada supressão e cada devolução, dos dois lados (OS e laudo), gravam uma linha
de trilha que `<x-admin.visibility-trail>` mostra na própria linha da tabela — um componente para as
duas telas, porque a equipe lê uma esperando a outra. As colunas de estado são só o interruptor do
estado corrente, e devolver o registro zera as três: sem a trilha, republicar apagava quem suprimiu e
por quê. É aqui que o rastro aparece e **só** aqui — nada de trilha em superfície pública nem na API
(ver .ai/rules/inspections.md, "A supressão deixa rastro depois de desfeita"). Quem devolve também
vai para a trilha, então `restore()` recebe o `$request->user()`.

## Laudo contestado tem filtro, pendência e é aqui que se suprime
`admin.inspections.index` (`/admin/vistorias`, menu Frota) é a lista de vistorias da plataforma
inteira, com `?contestadas=1`, `?suprimidas=1` e busca por código, placa, chassi ou emissor. O
caminho até ela é o cartão de Pendências da visão geral ("laudos contestados"), como nas OS.

É a **única** tela que mostra o laudo suprimido: a consulta é direta, sem
`Vehicle::inspectionsVisibleTo` e sem `InspectionRedactor`, porque quem suprimiu precisa continuar
vendo o que tirou para poder devolver. A ficha do veículo, o PDF e `/laudo/{código}` seguem sem ele.

Contestar é do proprietário e só marca; suprimir é daqui, por
`App\Services\Inspection\InspectionPublicVisibilityService`, que grava `hidden_by_user_id` e
`hidden_reason` (ver .ai/rules/inspections.md). Diferente da OS, **não há hodômetro para
recalcular**: a leitura da vistoria nunca alimentou `vehicles.current_kilometers`. Use para fraude
confirmada e chassi trocado, não para acalmar um proprietário incomodado — é por isso que a alavanca
não é dele.

## Vínculo de propriedade errado: é a equipe que encerra, pela ficha do veículo
`POST admin/veiculos/{vehicle}/proprietarios/{user}/encerrar` (`admin.vehicles.end-ownership`, botão
"Encerrar vínculo" em `admin.vehicles.show`, com `data-confirm` e motivo **obrigatório**) passa por
`App\Services\Vehicle\VehicleOwnershipEndingService::endByTeam`. O vínculo **não** é apagado:
`is_current_owner` vira falso, `sale_date` recebe o dia e ficam gravados
`ownership_ended_by_user_id` e `ownership_ended_reason` em `user_vehicles`, mais um `Log::info`. O
ex-dono recebe `VehicleOwnershipEndedByTeamNotification` (só e-mail, sem o motivo); as manutenções
continuam no chassi. Sem outro dono atual, o veículo volta a aceitar o vínculo por placa e RENAVAM
(`VehiclePolicy::link`). Use quando o vínculo foi feito na conta errada ou quando o comprador não tem
como enviar o CRLV-e. Quem tem o CRLV-e no nome não precisa da equipe: `claimExisting` já tira o
dono anterior.

Se a **mesma conta** volta a ser dona (por placa e RENAVAM em `VehicleController::linkToUser` ou pelo
CRLV-e em `claimExisting`), o vínculo antigo é reaproveitado e as marcas do fim da posse
(`UserVehicle::REOPENED_OWNERSHIP`: `sale_date`, `ownership_ended_by_user_id`,
`ownership_ended_reason`) voltam a nulo; o encerramento continua no log. Todo novo caminho que
reaproveite o vínculo com `updateExistingPivot` precisa somar essas colunas, senão um dono atual
aparece como vendido ou encerrado pela equipe.
