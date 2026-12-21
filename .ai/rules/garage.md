---
paths:
  - 'resources/views/garage/**'
  - 'app/Http/Controllers/Web/Garage/**'
  - 'app/Support/Vehicle/DealerStock.php'
  - 'app/Models/Workshop.php'
  - 'app/Http/Controllers/Web/User/WorkshopDirectoryController.php'
---

# Garage

## Stock screens authorize with canViewStockVehicleHistory
Garage vehicle and maintenance screens authorize with User::canViewStockVehicleHistory (stock of this dealer: current owner, or consignment with an approved power of attorney). Editing and registering a maintenance need the current owner (VehiclePolicy::update / addMaintenance); consignment is read-only. The stock list goes through App\Support\Vehicle\DealerStock (search, filters, order and view in the query string).

## Agregado e faixa de procedência também são listagem
O que o lojista não pode ler não entra em contagem, em data nem em ponto da faixa. `DealerStock`
carrega `maintenances_count`, `verified_maintenances_count`, `maintenances_max_maintenance_date` e
`provenanceStripMaintenances` pelo recorte de `Vehicle::maintenancesVisibleTo` (scope
`visibleInHistoryTo` + tenant de quem não tem o histórico liberado), num método só —
`DealerStock::visibleMaintenances` — alimentado por uma consulta memoizada dos ids com histórico
visível, que reusa a condição de `withVisibleHistory` para não existirem duas versões da regra.

Crus, eles vazavam o histórico anterior de um veículo em consignação **sem** liberação, na mesma tela
em que a coluna "Procedência" dizia "Só o que você registrou": medido, o card trazia "Última
manutenção em 15/03/2026" (serviço do proprietário) e a faixa desenhava um ponto por manutenção com
data e selo no `title`/`aria-label` — e, com `href`, um link para o registro. É o mesmo buraco que o
docblock de `Maintenance::isVisibleInHistoryTo` descreve para registro individual: **um agregado é
listagem**, e listagem e autorização têm de responder a mesma coisa.
`tests/Feature/Garage/DealerStockHistoryVisibilityTest.php` guarda os dois lados (fecha sem liberação
e com contestação; abre com o proprietário liberando e no estoque próprio).

O Início do Lojista (`Garage\DashboardController`) escapa por construção, não por cuidado: ele só
lista `$historyVehicles`, filtrado por `canViewStockVehicleHistory`. Mas carrega
`provenanceStripMaintenances` cru para **todo** o estoque — medido, hoje não vaza; no dia em que
alguém desenhar um card a partir de `$vehicles`, vaza. Carregue com o mesmo recorte antes.

## Maintenance form returns to the vehicle
Coming from the vehicle page (?vehicle_id=), the maintenance form sends return_to=vehicle and saving redirects to the vehicle page with #manutencao-{id}; initVehicleDetails (resources/js/vehicle-timeline-portal.js) opens the tab that holds it and scrolls to it. Kilometers are never prefilled with today's odometer nor get min: the form shows the accepted range for the date (data-mileage from App\Support\Vehicle\MaintenanceMileageContext, resources/js/garage-maintenance-form.js), and VehicleMileageService validates on the server.

## Lojista não decide registros de oficinas
A tela e o aviso de registros de oficinas são do Proprietário (/usuario/registros-de-oficinas). WorkshopRecordsArrivalNotifier ignora conta de lojista.

## O portão da oficina é o mesmo da loja, e por um motivo mais forte
`EnsureWorkshopApproved` ('workshop.approved' na web, 'workshop.approved:api' na API) espelha o portão
do lojista: oficina em análise só abre `workshop.profile.*` na web e só lê na API. O motivo é o do
lojista elevado — a oficina escreve no histórico permanente de um chassi **com o Selo da oficina**,
que é o que o comprador confere em /v/{código}, move o hodômetro do veículo e manda convite por
e-mail e WhatsApp para terceiros; e um selo emitido não volta atrás. Estado em `workshops.status`
(`App\Enums\WorkshopStatus`, + reviewed_by/reviewed_at/review_notes), decidido por
`App\Services\Workshop\WorkshopReview` na aba "Em análise" de /admin/oficinas, com
`WorkshopApprovalDecidedNotification` para a conta (não confundir com
`WorkshopReviewDecidedNotification`, que é a resposta da oficina sobre uma declarada).

Com o portão em pé, o selo não depende mais de vínculo provado com o veículo (ver
`.ai/rules/models.md`, "O selo não espera o proprietário"): a identidade conferida aqui é o que
responde "quem é essa oficina?", e foi o que permitiu devolver o selo ao caso legítimo.

`status` **não** é fillable e a migration marca 'approved' tudo o que já existia; a WorkshopFactory
nasce aprovada (`pending()`/`rejected()` para a fila). Diferenças deliberadas em relação ao lojista:
conta de oficina **sem** linha em `workshops` passa pelo portão (não há o que conferir, e sem ela não
se registra OS nem sai selo), /admin/oficinas abre em "Todas" porque a página também é o diretório, e
não existe `resetForDocumentChange` porque "Minha oficina" não edita o CNPJ — há teste guardando isso.

No 403 da API o portão manda `error_code`: `WORKSHOP_PENDING` (frase em inglês "Your workshop is
still under review…" **inalterada**, porque app publicado compara por ela) ou `WORKSHOP_REJECTED`
(frase própria em pt-BR, sem "under review"). Antes as duas recebiam a frase do pendente e o app
dizia à recusada, para sempre, que ela registraria OS quando a equipe aprovasse. Mesmo formato do
`WRONG_PORTAL` de `Api\AuthController`; testes em `tests/Feature/WorkshopApprovalGateTest.php`.

## Oficina recusada não é oferecida
O portão trata de **escrever**; ser **anunciada** é outra coisa, e ficou aberta até 11/12/2026: a
equipe recusava o cadastro e a oficina seguia no diretório da rede, e podia ser escolhida como
autora de uma declarada — caindo na fila de validação (`WorkshopReviewService`) de um cadastro que o
produto já tinha negado. A régua é `App\Models\Workshop::scopeListedPublicly()` e vale nos quatro
lugares que oferecem oficina: `/usuario/oficinas` (`Web\User\WorkshopDirectoryController`),
`GET /api/v1/workshops` (`Api\WorkshopController::index`) e os seletores de "declarar manutenção"
do proprietário (`Web\User\MaintenanceController::workshops`) e do lojista
(`Web\Garage\MaintenanceController`, no `create` **e** no `networkWorkshopIdFor`, senão o nome
digitado ainda viraria vínculo).

Duas fronteiras são decisão, não descuido, e têm teste
(`tests/Feature/WorkshopDirectoryStatusTest.php`, mais o caso do lojista em
`tests/Feature/Web/GarageMaintenanceFormTest.php`):

- **em análise continua listada** — ela espera a equipe, não foi recusada, e sem aprovação não
  escreve nada mesmo; sumir com ela puniria a espera e tiraria do proprietário o vínculo com a
  oficina onde o serviço aconteceu;
- **a ficha de uma oficina conhecida continua resolvendo** — `GET /api/v1/workshops/{id}` e
  `$maintenance->workshop` não passam pelo escopo, senão o nome da oficina sumiria de uma OS que já
  está no histórico do chassi.

A régua tem duas metades, e a segunda é a que fecha de fato: o escopo cuida do que o produto
**oferece**, e `Workshop::offeredRule()` cuida do que ele **aceita** — o `workshop_id` que chega
vale nas quatro rotas de escrita (`Web\User\MaintenanceController::validateMaintenance`,
`Web\Garage\MaintenanceController::store`, `Api\V1\StoreMaintenanceRequest` e
`UpdateMaintenanceRequest`), porque um `exists:workshops,id` não olha a situação e uma página aberta
antes da recusa, ou a lista em cache no app, ainda manda o id. Nas duas rotas de correção a regra
recebe a oficina já vinculada e continua aceitando ela: é a mesma fronteira de cima, vista do lado
de cá. Pelo mesmo motivo o seletor de correção (`MaintenanceController::workshops($alreadyLinkedId)`)
acrescenta essa oficina à lista — o `x-ui.select` só renderiza `<option>` do mapa que recebe, então
sem ela o campo abriria no placeholder e salvar uma correção de quilometragem apagaria a autoria da
OS em silêncio.

## O portão da loja vale na web e na API
`EnsureGarageApproved` protege os dois clientes: na web a loja em análise só abre `garage.profile.*`
(lista de liberação, então rota nova nasce fechada) e na API, com `garage.approved:api` no grupo
`auth:sanctum` de `routes/api.php`, ela só lê — qualquer método que não seja GET/HEAD/OPTIONS volta
403 com a mensagem em inglês do envelope. O modo é parâmetro explícito, não `expectsJson()`: cliente
sem `Accept: application/json` receberia o redirect da web. Só na web o portão não bastava — o app
fala pela API e era caminho livre para criar veículo, escrever no histórico de um chassi e mandar
convite para terceiros (`/maintenances/{id}/invites`).

## O que é só da conta fica fora do portão, por rota
O portão da API bloqueia por método, e isso pegava também o que não escreve no domínio: `POST
/logout` voltava 403 (o app limpava a sessão local e o token Sanctum seguia valendo), `DELETE /me`
também (a App Store exige exclusão de conta dentro do app), e sem `POST /fcm-tokens` a conta em
análise nem recebia o push da decisão. Essas rotas — logout, `/me` (ler, editar, excluir, avatar,
senha), sino (`/notifications…`) e `/fcm-tokens` — moram num grupo `auth:sanctum` **sem**
`garage.approved:api` nem `workshop.approved:api` em `routes/api.php`, ao lado do grupo do portão.
As de `routes/api-two-factor.php` já estavam fora.

A exceção é por rota, nunca por método nem dentro do middleware: rota nova vai para o grupo do
portão e nasce bloqueada. `tests/Feature/Api/ApprovalGateExemptRoutesTest.php` lê as rotas
registradas e trava a lista exata das escritas autenticadas sem portão; entrar nela é decisão — a
rota não pode tocar veículo, histórico de chassi nem falar com terceiros. `POST
/vehicles/{id}/export-pdf` (ability de leitura, mas POST) ficou no portão de propósito: a conta em
análise não tem veículo para exportar.
