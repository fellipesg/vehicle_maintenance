---
paths:
  - 'app/Policies/**'
---

# Policies

## O isolamento não tem contexto ambiente, e não vai ter escopo global
Quem separa uma conta da outra neste projeto são as policies deste diretório **mais** o scope de
visibilidade da consulta (`Vehicle::maintenancesVisibleTo` e `::inspectionsVisibleTo`, o scope
`visibleInHistoryTo` e os pares em memória `Maintenance::isVisibleInHistoryTo` e
`VehicleInspection::isVisibleInHistoryTo`). Não existe `tenant` ambiente guardado pela requisição,
não existe `app/Models/Scopes/`, nem `#[ScopedBy]`, nem `addGlobalScope` — e isso é escolha, não
esquecimento. `TenantIsolationHasNoAmbientContextTest` tranca as duas metades, e a metade do
middleware é verificada na pilha **resolvida** (global, grupos e aliases do kernel, não só o que
a rota declara): `gatherMiddleware()` devolve `web`/`api` sem expandir, então um
`$middleware->append(...)` passaria por baixo de uma checagem feita só por rota. A varredura de
models é recursiva sob `app/Models` (subdiretório conta), e uma terceira asserção varre `app/`
procurando o nome `TenantContext` — classe de volta, ou leitor novo dentro de um controller ou
service, não passaria por nenhuma das duas metades. A varredura é por código-fonte, não por
`class_exists()`: com `vendor/` desatualizado o classmap ainda aponta para o arquivo apagado, e o
autoloader falha o `include` em vez de devolver `false`.

`App\Support\TenantContext` e o middleware `tenant` existiam e foram **removidos**: `id()` e
`tenant()` tinham zero leitores em `app/`, `tests/` e `resources/`, e o único escritor era o
middleware, aplicado em `routes/web.php`, `routes/api.php` e `routes/api-two-factor.php` só para
preencher um estático que ninguém lia. O custo não era desempenho, era leitura: quem achava a classe
assumia isolamento automático e escrevia consulta confiando nele. Remover não mudou autorização
nenhuma, justamente porque quem nega sempre foi a policy.

Escopo global por tenant não entra no lugar, por quatro razões medidas:

1. **`vehicles` não tem `tenant_id`**, de propósito: o histórico pertence ao chassi e atravessa
   donos (`.ai/rules/models.md`, "O selo não espera o proprietário"). O objeto central do produto
   não é escopável, então o escopo cobriria as folhas e deixaria a raiz aberta.
2. **Nos models que têm `tenant_id`, `tenant_id = o meu` é a resposta errada.** `maintenances.tenant_id`
   é **nulo** na OS de veículo sem dono (`OwnerlessMaintenanceService::tenantIdFor`), e a oficina autora
   lê por `workshop_id` a OS que registrou em veículo de **qualquer** tenant. Um escopo global faria o
   `findOrFail` de `Api\MaintenanceController::show` responder 404 para a oficina na OS dela, e sumiria
   com a OS sem dono da fila de quem for assumir o carro.
3. **A travessia é a maioria dos leitores, não a exceção**: admin (e `.ai/rules/admin.md` proíbe
   escopar listagem de admin por tenant), busca pública e `/v/{código}` (sem autenticação), lojista
   em consignação com histórico liberado (`VehiclePolicy::viewFullHistory`), mais 10 comandos de
   console e 2 jobs que consultam esses models **sem requisição**.
4. **Sem contexto, o escopo mente.** Fora de uma requisição não há tenant: o escopo devolveria zero
   linha em silêncio (quebrando job, comando e página pública) ou viraria no-op em contexto nulo — e
   aí não é garantia, é a mesma ilusão que o `TenantContext` era, agora dentro da consulta.

Precisão a mais na consulta é bem-vinda **explícita e no ponto de uso** (como as duas restrições de
`tenant_id` em `Vehicle`), nunca como padrão invisível. Se um dia o escopo global voltar à mesa, ele
chega com a lista de quem atravessa na mão e com o comportamento sem contexto decidido antes da
primeira linha.

## Workshop changes only the order it registered
MaintenancePolicy::update/delete usa `Maintenance::isAuthoredByWorkshopId`: com selo é o `verified_workshop_id`; **sem** selo é o `workshop_id` junto com `registered_by_type` workshop — a OS de um período em que o selo dependia de vínculo provado com o veículo (ver "O selo não espera o proprietário" em models.md) continua sendo da oficina, que precisa poder corrigir e excluir o que registrou. A record that an owner or dealer declared citing the workshop (workshop_id, no seal) stays with whoever declared it; the workshop can view it but not change it, in the API (Flutter) and on the web. Other accounts change only declared records of their own tenant; a sealed record is never changed by them. Web controllers call Gate view first and redirect with a friendly error before Gate update, so the declared-but-cited case does not become a bare 403.

## Confirmar declarada é emitir selo: `confirmReview` exige independência, `review` não
`MaintenancePolicy::review` é a fila de validação inteira (confirmar **e** não reconhecer) e segue
sendo só "cita a minha oficina, e ainda espera resposta". A independência fica em
`confirmReview`, a metade que emite o Selo da oficina (`App\Support\Vehicle\IssuerIndependence`).
Não junte as duas: rejeitar não emite nada, e negar as duas respostas prende o pedido na fila para
sempre quando o carro vira do tenant da oficina depois do pedido —
`Maintenance::scopeAwaitingReviewBy` não olha posse. Mesmo invariante, outro código, em
`VehicleInspectionPolicy::create` (`?Vehicle` opcional) e em `update`/`delete`, com
`DENIED_OWN_VEHICLE`. Ver `.ai/rules/issuer-independence.md`.

## Only the current owner changes a declared record
Besides the tenant, MaintenancePolicy::update/delete require the account to be the vehicle's current owner (VehiclePolicy::addMaintenance, the user_vehicles pivot with is_current_owner in the account's tenant). A dealer holding the car on consignment keeps seeing what it declared but cannot edit or delete it (API and web). An owner-portal account that no longer owns the vehicle (removed it, sold it, lost it to another account's claim) sees nothing of it: the maintenances leave its lists/counts (`Maintenance::scopeOnVehiclesCurrentlyOwnedBy`, used by `OwnerDashboard::maintenancesOf` and the API list), `Maintenance::isVisibleInHistoryTo` and `Vehicle::maintenancesVisibleTo` return nothing for it, and its database notifications about the vehicle are deleted (`VehicleNotificationPurger`). The history stays with the chassis; never delete maintenances. That denial carries the code MaintenancePolicy::DENIED_NOT_CURRENT_OWNER; the owner portal reads it with Gate::inspect to explain "O veículo não está mais na sua conta". The policies return Illuminate\Auth\Access\Response, so a policy that delegates calls ->allowed(). MaintenancePhotoPolicy and InvoicePolicy::update/delete delegate to MaintenancePolicy::update (changing a photo or an invoice changes the maintenance); InvoicePolicy::view still follows MaintenancePolicy::view.

## API link claims an unowned vehicle with plate and RENAVAM
VehiclePolicy::link allows the current owner, and any account when no other tenant is the current owner. POST /api/v1/vehicles/{id}/link then requires license_plate and renavam matching the vehicle (LinkVehicleRequest, VehicleOwnershipService::documentMatchesVehicle), throttled by vehicle-link. A vehicle another tenant currently owns stays 403 even with the right document. Ownership claimed this way is not verified; only a CRLV-e import verifies it. POST /api/v1/maintenances for any non-workshop account authorizes VehiclePolicy::addMaintenance, like the web stores; a consignment dealer or an admin gets 403 instead of moving the owner's odometer with a record nobody can undo.

## OS sem proprietário: oculta e anexos pendentes
MaintenancePolicy::view nega a OS oculta (hidden_from_public_at) para quem não é a oficina autora nem quem ocultou. InvoicePolicy::view nega a nota enquanto Maintenance::hidesAttachmentsFrom (OS sem dono sem aceite do proprietário), exceto para a oficina autora e para o dono atual com posse comprovada (prévia, ver models.md); o dono sem comprovação continua de fora. Só o dono atual (VehiclePolicy::update) decide (MaintenanceOwnerDecisionService::decide).

## A oficina é da conta: `WorkshopPolicy::view` escopa por tenant
`WorkshopPolicy::view` compara `tenant_id`, como `update` e `delete` — ele devolvia `true` sem
checar nada. Os únicos consumidores são `WarrantyTemplateController::index` e `::show`, então era por
ali que qualquer conta do app lia nome, prazo e termo de garantia de **qualquer** oficina. O
diretório de oficinas (`GET /api/v1/workshops`, `/api/v1/workshops/{id}`, `/usuario/oficinas`) não
passa por policy nenhuma e continua aberto; `viewAny` não tem consumidor. A ability não substitui a
policy: `workshops:read` diz que o token pode ler oficina, a policy diz **qual**. As duas rotas que
chamam `view` ficam com `ability:workshops:read` (ver a regra de `middlewareFor` em
`.ai/rules/routes.md`).

## Garantia é promessa da oficina: só o portal dela emite, nas duas pontas
Quem decide de quem é a garantia é **quem chama o applicator**, não o applicator. Em
`MaintenanceWarrantyApplicator::sync(..., ?Workshop $workshop)`, o `$workshop` recebido *é* a
autorização: `resolveTemplate` só filtra `workshop_id` + escopo + `is_active`, e a validação só exige
`exists:warranty_templates,id`. Então a oficina que chega ali tem que ser a do portal de quem está
gravando — `$user->isWorkshop() ? $user->workshop : null` —, nunca a que a requisição citou em
`workshop_id`.

`Api\MaintenanceController::store` resolvia por `workshop_id` e era por ali que uma conta de
proprietário ou de lojista emitia garantia em nome de oficina alheia: declarava a OS citando a
oficina (com a nota fiscal que `RequiresInvoiceWhenWorkshopAssigned` exige) e, no mesmo corpo, mandava
um `general_warranty_template_id` ou `items.*.warranty_template_id` ativo dela — a garantia nascia com
o nome e o termo copiados do modelo, atribuída a quem nunca prometeu nada, e o 201 ainda devolvia esse
termo (a mesma leitura que `WorkshopPolicy::view` tinha acabado de fechar em
`WarrantyTemplateController`). O `update` da API e `Web\Workshop\MaintenanceController` já faziam
certo; os outros portais web nem oferecem o campo. Conta de oficina **sem** oficina cadastrada
(`isWorkshop()` true, `workshop` null) caía no mesmo caminho e também fica de fora.

Não transforme isso em 422: na criação, modelo que não resolve é ignorado em silêncio de propósito
(`.ai/rules/models.md`, "Garantia emitida só acaba por escolha explícita e válida" — recusar
derrubaria a OS inteira), e nenhum cliente legítimo fora do portal da oficina consegue nem **ler** os
modelos para preencher o campo. Testes:
`tests/Feature/Api/MaintenanceWarrantyIssuerTest.php`.

## Fotos: o recurso por conta vem antes de tudo
MaintenancePhotoPolicy::view/create/delete negam primeiro quando a conta não tem as fotos das manutenções (App\Support\Maintenance\MaintenancePhotoAccess, flag Pennant ligada pelo admin; ver features.md) e só depois seguem a MaintenancePolicy. O envio pela API passa por `create` (StoreMaintenancePhotoRequest). Foto negada nunca ganha URL assinada, e as rotas autorizadas (API e web) respondem 403.

## Ver um registro é ver o que a listagem daquele veículo mostra
A regra de visibilidade do histórico mora em `Maintenance::isVisibleInHistoryTo`, par em memória da consulta de `Vehicle::maintenancesVisibleTo` (scope `visibleInHistoryTo` + restrição de tenant de quem não passa em `VehiclePolicy::viewFullHistory`). `MaintenancePolicy::view` chama esse método, e `MaintenancePhotoPolicy::view` e `InvoicePolicy::view` seguem a `MaintenancePolicy::view` — mudar uma das duas formas pede mudar a outra. Nunca autorize registro individual por `VehiclePolicy::view`: o lojista entra nela desde que declara a consignação, e era por ali que ele enumerava ids em `/fotos-manutencao/{id}`, `/notas-fiscais/{invoice}` e nas rotas da API para abrir anexo de dono anterior que a listagem esconde dele. A oficina continua sendo o caso à parte, decidido na policy antes disso: ela vê a OS que registrou (`workshop_id`), em qualquer veículo e mesmo oculta, e nada além dela. O método usa `loadMissing('vehicle')`, não `$this->vehicle`: com `preventLazyLoading` fora de produção, a autorização quebraria em vez de responder. A busca pública não passa por policy e segue com a exceção de `.ai/rules/public-lookup.md` e `api.md`.
A OS contestada pelo proprietário (`owner_disputed_at`) **não** entra nessa regra: contestar marca e
não esconde, então `hiddenFrom` e o scope `visibleInHistoryTo` continuam olhando só
`hidden_from_public_at`, que hoje apenas a equipe escreve (ver models.md, "O proprietário contesta;
esconder é da equipe"). Quem vê a OS contestada vê a marca, não a ausência.

## Comentário do blog: autor ou admin
`BlogCommentPolicy::delete` deixa o autor apagar o próprio comentário e o admin apagar qualquer um; qualquer outra conta recebe 403. Ver blog.md.
