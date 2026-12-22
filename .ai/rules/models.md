---
paths:
  - 'app/Services/Maintenance/MaintenanceVerificationStamper.php,app/Models/Maintenance.php,app/Models/MaintenancePhoto.php,app/Services/Maintenance/**,app/Support/Maintenance/MaintenanceRedactor.php'
---

# Models

## Escopo global de tenant não entra em model nenhum
Antes de pôr `#[ScopedBy]`, `addGlobalScope` ou qualquer filtro automático de `tenant_id` num model
daqui, leia "O isolamento não tem contexto ambiente, e não vai ter escopo global" em
`.ai/rules/policies.md`. Resumo: `maintenances.tenant_id` é nulo na OS sem dono e a oficina autora lê
por `workshop_id` em qualquer tenant, então um escopo global faz o `findOrFail` da API responder 404
para a oficina na própria OS. O isolamento é por policy mais scope de visibilidade **no ponto de
uso**. `TenantIsolationHasNoAmbientContextTest` falha se um escopo global aparecer.

## Procedência só via MaintenanceVerificationStamper
registered_by_type, verified_at, verified_workshop_id e verification_code não são fillable. Selo (workshop) só quando o ator é oficina e workshop_id da manutenção é o da oficina. Código RVL-XXXX-XX gerado com retry. Manutenção verificada não é editável/apagável por não-oficina.

E **nunca** sobre veículo que o tenant da própria oficina possui: `applyWorkshopSeal` é o gargalo
único do selo e confere independência ali, com `App\Support\Vehicle\IssuerIndependence`. Cada
chamador trata a recusa de um jeito (o `stamp` cai em declarada, o backfill pula, a fila de validação
nem enfileira). A regra inteira, com o que ela decide sobre posse não verificada e consignação e com
o que ela **não** cobre (duas contas do mesmo humano), está em `.ai/rules/issuer-independence.md`.

## O selo não espera o proprietário
Oficina **aprovada** (`.ai/rules/garage.md`) sela a OS que registrou em **qualquer** veículo, com ou
sem proprietário cadastrado, e o registro entra no histórico do chassi na hora. O histórico pertence
ao chassi e é o ativo do produto: ele não depende de um terceiro clicar, e silêncio não vira veto.

Houve um período em que o selo em carro com dono exigia vínculo provado com o veículo
(`WorkshopVehicleLink`, removido). A regra caiu porque cobrava o preço no caso central — oficina
credenciada atendendo cliente novo cujo carro já tem conta — e podia deixar aquela oficina sem selo
para sempre se o dono ignorasse o aviso. O risco que ela endereçava ("quem é essa oficina escrevendo
no carro de terceiro?") passou a ser coberto por outras três coisas, que juntas valem mais:

1. **identidade**: só oficina de CNPJ conferido e aprovada por um admin registra (`EnsureWorkshopApproved`);
2. **aviso**: o dono atual é avisado na hora (`WorkshopRecordRegisteredNotification`);
3. **resposta**: ele pode contestar, sem CRLV-e, e a contestação aparece em todas as superfícies.

`provenance_label` não chama de "Selo da oficina" um registro de oficina sem selo — não existe mais
caminho que crie um, mas dados daquele período continuam valendo.

Em carro **com** dono o registro nasce com `owner_status` nulo (é manutenção comum do histórico
dele); **sem** dono, nasce `pending` e espera quem assumir o veículo (fluxo de convite e decisão).

Data de manutenção futura é recusada na validação das quatro superfícies (`before_or_equal:today`).

## O proprietário contesta; esconder é da equipe
**O dono não oculta mais registro nenhum.** O `hide_from_public` saiu de
`MaintenanceOwnerDecisionService::decide`, e a razão é o próprio produto: o histórico pertence ao
chassi e é o ativo, e aquele ocultar apagava justamente o que o comprador precisa ver — sem deixar
sinal, o que torna "carro sem histórico" indistinguível de "histórico suprimido". Quem escondia era
quem tinha interesse em esconder.

No lugar entrou `dispute`, a única ação que **não** exige `ownership_verified_at`: basta ser o dono
atual, e o registro ser de oficina (`Maintenance::isDisputable` = `registered_by_type` workshop, com
selo ou sem — o que o próprio dono ou o lojista declarou ele resolve editando). Contestar **marca e
não esconde**: grava `owner_disputed_at`/`owner_disputed_by_user_id`/`owner_dispute_reason` (nenhum
fillable), o registro continua em TODAS as superfícies com o aviso "Contestada pelo proprietário"
(`provenance-card`, `provenance-seal`, `/v/{código}`, PDF, busca pública e linha do tempo), a oficina
autora é avisada (`MaintenanceDisputedNotification`, é ela quem corrige ou exclui) e o caso entra na
fila do admin. O comprador fica com **mais** informação, não menos. Vincular depois limpa a
contestação (vincular é aceitar) e `withdrawDispute` desfaz.

O texto do proprietário (`owner_dispute_reason`) **não** vai para a busca pública: lá só a marca. Ele
aparece para o próprio dono, para a oficina (na notificação) e no admin.

Esconder de verdade continua existindo, mas só com um humano responsável:
`App\Services\Maintenance\MaintenancePublicVisibilityService` é a única escrita de
`hidden_from_public_at`, chamada de `admin.maintenances.hide`, e grava `hidden_by_user_id` e
`hidden_reason`. É o fim de linha de uma contestação que a equipe confirmou (fraude, chassi errado) ou
de um pedido de remoção que a empresa honre. `hiddenFrom` e o scope `visibleInHistoryTo` seguem
olhando só `hidden_from_public_at` — contestação não entra ali, e as duas formas continuam casadas
como policies.md exige.

**Registros ocultados antes desta mudança continuam ocultos**: republicar na marra o que alguém
exerceu como direito de oposição é decisão de produto e jurídico, não de migration.

## A supressão da OS tem trilha, porque republicar zera as colunas
`maintenance_visibility_events` (`App\Models\MaintenanceVisibilityEvent`) grava uma linha por
supressão e por devolução, com ator, motivo e horário. O porquê, a forma (append-only, mesma
transação, `restore()` exigindo o admin, `occurred_at` ao lado de `created_at`) e a regra de não
vazar para fora do admin estão em .ai/rules/inspections.md, "A supressão deixa rastro depois de
desfeita" — os dois serviços são irmãos e a trilha é a mesma dos dois lados de propósito.

Aqui zerar as três colunas na devolução não é só coerente, é **obrigatório**:
`scopeCountsTowardOdometer` (abaixo) lê `hidden_by_user_id`, então deixar o nome preso na coluna
depois de republicar tiraria a OS da conta do hodômetro para sempre. E hoje são **dois** leitores da
mesma coluna, não um: `VehicleOdometerLog::maintenanceCounts` espelha o scope para virar a chave
`counts_toward_odometer` da leitura projetada (abaixo), e o `MaintenanceObserver` a chama justamente
quando `hidden_by_user_id` muda. É por isso que o histórico precisava de tabela própria e não de
`restored_at`/`restored_by_user_id` ao lado.

**A categoria do motivo** (`App\Enums\SuppressionCategory`: `chassi_errado`, `fraude_confirmada`,
`exigencia_legal`) vai no estado (`hidden_reason_category`) **e** na trilha (`reason_category`), dos
dois lados. O texto livre continua sendo o que explica o caso, mas não é legível por código: a lacuna
que a supressão deixa no histórico do chassi precisa ser tratada conforme a razão — OS lançada no
chassi errado nunca foi daquele carro e não deixa lacuna, fraude confirmada e exigência legal deixam
(`leavesGapInHistory()`) —, e inferir isso de uma string digitada é palpite. Hoje quem faz essa pergunta é a lápide no chassi
(`App\Support\Suppression\HistoryGap`, .ai/rules/public-lookup.md) e o número agregado da política de
remoção (.ai/rules/legal.md). Obrigatória na ação do
admin, anulável na coluna: linha antiga é "não classificado" e **não** ganha categoria retroativa,
pelo mesmo motivo do backfill abaixo — e "não classificado" **conta** como lacuna, porque não afirma
que ela não existe. `restore()` zera a categoria com as outras colunas de estado; o
que houve fica na trilha.

**O backfill da migração não semeou as linhas do fluxo antigo.** Os eventos iniciais cobrem só o que
tem `hidden_by_user_id` não nulo, isto é, supressão de equipe. OS ocultada pelo próprio proprietário
(`hidden_from_public_at` com `hidden_by_user_id` nulo) nasce com trilha vazia: semear "a equipe
suprimiu" nelas inventaria um ato que não houve, e é exatamente essa diferença que o hodômetro usa.
No laudo o backfill não tem essa condição, porque `hidden_*` lá só é escrito pela equipe — a
assimetria é dos dados, não de descuido.

## Hodômetro: sai da conta o que foi contestado e o que a equipe suprimiu
`Maintenance::scopeCountsTowardOdometer` é o filtro de `VehicleMileageService` (apply, refresh e os
limites de km) e deixa de fora duas coisas: **o que o proprietário contestou** (`owner_disputed_at`)
e **o que a equipe tirou de circulação** (`hidden_by_user_id`). Era por aí que uma quilometragem
absurda entrava e não saía mais.

As duas juntas, e nessa ordem, por um motivo: sem a segunda, a ação mais fraca (a declaração de uma
das partes) limpava o número e a mais forte (a supressão decidida depois da análise) não — o km de um
registro que ninguém mais vê continuava público e continuava sendo o **piso de plausibilidade**,
recusando toda OS nova abaixo dele. Um erro de chassi de 500.000 km trancava o veículo para sempre, e
o dono nem podia contestar, porque `hiddenFrom` já tinha tirado o registro das telas dele.

O ocultar do **fluxo antigo**, que era do proprietário, continua contando: ali o serviço aconteceu e
ele só se opôs à publicação. Esses registros têm `hidden_from_public_at` com `hidden_by_user_id`
nulo, e é essa diferença que o scope usa — não o fato de estar oculto.

Toda mudança no que conta recalcula na hora: `dispute`, `withdrawDispute`, `decide`
(MaintenanceOwnerDecisionService) e `hide`/`restore` (MaintenancePublicVisibilityService). Sem isso o
veículo fica com o km velho até a próxima gravação qualquer.

## Hodômetro: toda leitura deixa linha em `vehicle_odometer_readings`
O veículo tem **um** odômetro, e o km dele morava em quatro colunas de três tabelas
(`vehicles.current_kilometers`, `vehicles.odometer_at_registration`, `maintenances.kilometers`,
`vehicle_inspections.odometer_km`). Nenhuma delas é "a leitura": é por isso que o lembrete de revisão
quase nunca dispara (o km corrente é o âncora) e que o teto de plausibilidade tinha furo.

`vehicle_odometer_readings` é a fonte da verdade **do odômetro** — não da OS nem do laudo, que seguem
donos dos dados deles. É uma **projeção de mão única**: a origem escreve na coluna dela, e a leitura
acompanha. Quem escreve na tabela é só `App\Services\Vehicle\VehicleOdometerLog`, e cada
`recordFrom*` é um **upsert pela origem** — corrigir o km de uma OS corrige a leitura dela em vez de
empilhar uma segunda. O `unique` em `maintenance_id` e em `vehicle_inspection_id` garante isso no
banco, não só no código (é também o que deixa o backfill rodar de novo sem medo).

Quem alimenta são **observers de model**, não chamadas nos controllers: são seis superfícies gravando
OS e três gravando hodômetro de cadastro, com assinaturas diferentes, e a projeção não pode depender
de nenhuma delas lembrar.

| Origem | Gancho | Conta para o hodômetro |
| --- | --- | --- |
| cadastro e edição do veículo | `VehicleObserver`, espelhando `odometer_at_registration` | sim |
| OS | `MaintenanceObserver` | sim, menos contestada e suprimida |
| laudo da cautelar | `VehicleInspectionObserver` | **nunca** |
| relato do dono | `VehicleOdometerLog::recordOwnerReport`, nas três portas abaixo | sim, e move a coluna |

Três detalhes que não são óbvios:

- **`source` e `counts_toward_odometer` não são fillable**, nem as duas FKs de origem. Fillable,
  qualquer `update()` de controller marcaria uma autodeclaração como leitura de oficina — e é dessa
  distinção que depende o que pode alimentar taxa de rodagem e teto de plausibilidade.
- **Contestação e supressão viram a chave, não apagam a linha** (`syncCounts`): a leitura continua no
  histórico, com a marca, pelo mesmo motivo da seção anterior. O `MaintenanceObserver` separa os dois
  casos — km/data/veículo regravam a leitura; `owner_disputed_at`/`hidden_by_user_id` só viram a
  chave —, e é por isso que `dispute`, `withdrawDispute`, `decide`, `hide` e `restore` chegam à
  projeção sem saber que ela existe.
- **A leitura do cadastro nasce sem usuário**, de propósito: a coluna que ela espelha também não tem
  um. Quem cadastrou está em `user_vehicles`; o "quem registrou" é das origens que têm autor.

**A tabela já manda em `current_kilometers`.** `VehicleMileageService::refreshCurrentKilometers`
grava o maior km entre as leituras que contam (`VehicleOdometerLog::highestCountedKilometers`): a
coluna é valor derivado, cache de consulta, e não o dado. O antigo
`applyMaintenanceKilometers($vehicle, $kilometers)` **deixou de existir** — ele recebia o número para
não depender da ordem das escritas, e não precisa mais, porque os observers gravam a leitura dentro
do save da origem, antes de qualquer chamador chegar ao recálculo. Parâmetro que ninguém precisa é
parâmetro que volta a divergir.

Duas consequências:

- **O relato do proprietário move o hodômetro**, o que a fórmula antiga não permitia (ela só conhecia
  cadastro e OS). Tela que o grave ainda não existe; o caminho, sim.
- **Projeção vazia não é odômetro zero.** Veículo anterior aos observers, ou que o backfill ainda
  não alcançou, não tem leitura nenhuma — e o recálculo **se cala** nesse caso (`$highest === 0` e
  nenhuma leitura): deixa a coluna como está e espera o backfill, porque sobrescrever com zero
  apagaria o único lugar onde o número daquele veículo existe. A condição é "nenhuma leitura", não
  "maior km igual a zero": veículo cuja única OS foi contestada, sem hodômetro de cadastro, **vai**
  a zero, porque aí zero é a resposta e não a ausência dela. As duas pontas estão travadas em
  `VehicleOdometerFromReadingsTest`; mexer numa sem a outra transforma o conserto em coluna travada.
  O backfill continua sendo o certo a fazer antes de subir — o que mudou é que esquecê-lo deixa o
  número velho, e não um zero.

Ler a tabela direto em tela, relatório, PDF ou API continua não acontecendo: ela alimenta a coluna, e
as superfícies leem a coluna.

### Quem digita hodômetro fora de uma OS grava leitura, não coluna

São três portas, e todas gravavam `current_kilometers` na mão:

| Porta | Onde |
| --- | --- |
| edição do veículo pela API | `Api\VehicleController::update` |
| edição do veículo pela web | `Concerns\UpdatesVehicleDetails` |
| proprietário assume o carro que a oficina criou pelo chassi | `VehicleOwnershipService::claimUnclaimedWorkshopVehicle` |

Escrever a coluna ali deixou de funcionar no dia em que ela passou a ser derivada: na API o número
era apagado pelo recálculo **na mesma requisição** (a resposta já saía com o valor antigo), e nas
outras duas durava até a próxima OS. Agora as três gravam uma leitura `OwnerReport`, e a coluna sai
dela como sai de qualquer outra — então o número digitado tem lastro.

Três detalhes de quem for mexer nisso:

- **Só grava quando muda.** Os formulários reenviam o campo inteiro a cada edição; trocar a cor não
  é leitura de odômetro, e série temporal cheia de linhas idênticas é série que ninguém lê. A
  comparação é contra `current_kilometers`, que é o que o formulário mostrava.
- **Autodeclaração não puxa o odômetro para trás.** O relato entra no histórico, mas quem manda na
  coluna é o maior km que conta: OS registrada acima do número declarado continua ganhando.
- **Baixar o número na edição web é outra coisa**: conserta `odometer_at_registration` e, por
  tabela, a leitura do cadastro (corrigida no lugar, não empilhada). O relato é gravado do mesmo
  jeito — as duas afirmações são verdadeiras e cada uma tem a sua linha.

`OwnerReport` é a origem de "alguém com acesso ao veículo digitou", e não literalmente "o dono": na
API quem edita pode ser a loja em consignação. O nome ficou do caso principal.

### O backfill é manual, e o `--check` é o portão

`odometer:backfill-readings` alcança o histórico anterior aos observers. Ele **não** entra no deploy
nem no `Schedule`: no deploy, acoplaria a liberação de código a uma varredura de todos os veículos
sem ganhar nada (trocar o cálculo é outra liberação, decidida depois); no `Schedule`, um backfill que
roda sozinho toda noite esconderia o dia em que passou a divergir. Ordem de uso: `--dry-run`, depois
sem opção, depois `--check`.

`--check` compara, veículo por veículo, `highestCountedKilometersFromColumns` com a fórmula antiga
(`max(odometer_at_registration, maior km de OS que conta)`) e **sai com código de erro** se alguma
divergir. É `FromColumns`, e não `highestCountedKilometers`, porque a fórmula do outro lado não
conhece autodeclaração do dono: comparar a leitura dela faria o portão acusar divergência onde a
projeção está certa, e portão que grita sozinho deixa de ser lido.

**Portão que não conferiu nada não libera nada.** `--vehicle` com id que não casa com ninguém sai com
erro, em vez de dizer "nenhuma divergência" sem ter olhado uma linha — a mesma aprovação vazia que
`pint --test` dá dentro de `.claude/worktrees/**`. Banco sem veículo nenhum, esse sim, sai com
sucesso: é um fato, não um engano. Enquanto ele não der zero, trocar o cálculo de `current_kilometers` mudaria o número de
algum veículo sem ninguém saber qual. A comparação é contra a **fórmula**, não contra a coluna: a
coluna pode estar velha por um registro anterior ao recálculo, e isso é relatado à parte
(`vehicles:refresh-kilometers` resolve).

Rodar de novo é seguro — cada leitura é upsert pela origem. Quem grava é o **mesmo**
`VehicleOdometerLog` dos observers, de propósito: backfill que calcula por conta própria é backfill
que discorda da produção.

Comando de console guarda contador em propriedade: **zere no início do `handle`**. O console
reaproveita a instância, então duas chamadas no mesmo processo somam os contadores da primeira —
foi assim que um `--check` logo depois de outro relatou divergência já corrigida
(`BackfillOdometerReadingsCommandTest`).

A OS apagada leva a leitura dela pela **FK em cascata** (nenhum dos dois models usa `SoftDeletes`), e
o gancho de `deleted` existe só para dizer isso.

## Hodômetro: quilometragem implausível é recusada na entrada
`VehicleMileageService::assertMaintenanceKilometers` não confere só os registros vizinhos: acima
deles vale o **teto de plausibilidade** derivado do ano do veículo
(`VehicleMileageService::plausibilityCeiling`, 422 em pt-BR). Ele é o único teto no caso comum — uma
oficina registrando pela primeira vez, sem OS posterior —, em que antes `max:9999999` deixava passar
500.000 km num carro 2024. O número não fica só no registro: vira o `current_kilometers` e o piso de
toda OS seguinte, então um dígito a mais travava o veículo até um admin ocultar o registro
(`MaintenancePublicVisibilityService`). Recusar na entrada é mais barato que desfazer.

O teto é `PLAUSIBILITY_BASE_KILOMETERS` (50.000 km) + `PLAUSIBILITY_KILOMETERS_PER_YEAR`
(100.000 km) por ano de vida, com o ano-modelo contando inteiro. A folga é grande de propósito —
~274 km/dia, todos os dias, contra os 13.000 km/ano da média brasileira
(`config('maintenance_intervals.average_kilometers_per_year')`) e os 50.000 a 80.000 de um táxi: o
teto só pega quem digitou um dígito a mais, porque recusar um veículo real é pior que aceitar um
número alto. **Não aperte a folga sem o caso de uso na mão.**

### A folga de um ano foi revisada; ela não é o lugar de apertar

A folga (`PLAUSIBILITY_KILOMETERS_PER_YEAR` acima do teto do ano) só existe para o veículo que **já
está no topo da faixa do ano dele**: para qualquer veículo comum ela é invisível — num veículo de
dois anos o teto é 350.000 km com ou sem ela, inclusive para um táxi com 160.000 km rodados. Quem a
usa é só o caso extremo. Logo, encolhê-la **não ganha nada** contra erro de digitação (um dígito a
mais é 10×, recusado em qualquer valor dessa ordem) e só recusa o veículo real de rodagem alta, que é
exatamente o que a regra existe para não fazer. Medido antes de decidir; três alternativas foram
descartadas:

- **folga sempre, sem olhar o veículo** (teto do ano + folga, plano): afrouxa o caso comum de
  350.000 para 450.000 km num veículo de dois anos — justo o caso que o teto existe para pegar;
- **sem folga nenhuma**: trava quem está no topo da faixa (faixa aceita vazia, o veículo não soma nem
  um km até a virada do ano) e, pior, trava o laudo da vistoria cautelar de relatar a leitura que viu;
- **teto crescendo dia a dia** (idade fracionária em vez do degrau anual), que acabaria com o degrau
  e dispensaria a constante: o app roda em `UTC` (`config('app.timezone')`) e o espelho em JS usa a
  data local do navegador, então os dois discordariam em ~274 km nas horas em que as duas datas
  diferem — o teto mostrado no formulário deixaria de ser o teto do servidor, e
  `OwnerPortalScriptsTest` ficaria intermitente. Só vale junto com mandar o teto já calculado no
  `data-mileage`, o que muda o contrato do espelho.

O que estava quebrado era a folga **acumular**, não o tamanho dela: o termo "já rodado" era
ilimitado, cada leitura gravada somava mais um ano de folga e o cadastro sem teto fazia isso num
único pedido. Hoje o teto é `[fromYear, fromYear + uma folga]` e para aí — `test_the_slack_does_not_compound_across_records`
e `test_a_vehicle_well_inside_its_year_range_gets_no_extra_slack` travam as duas pontas.

**Veículo sem ano conhecido** (ano zero/nulo) não tem teto nenhum — não há de onde derivar, e chutar
um ano seria recusar por chute. É o único caso sem teto, e tem teste
(`tests/Feature/VehicleMileagePlausibilityTest.php`).

Para todos os outros o teto é função do ano e só dele: `[fromYear, fromYear + um ano de folga]`
(`plausibilityCeilingFor`). A folga existe porque parar exatamente na leitura atual deixaria a faixa
vazia — o veículo no topo da faixa do ano dele não somaria nem um km. O que o veículo **já registra**
(piso da data, `current_kilometers`, `odometer_at_registration`) entra no cálculo **só até o teto do
ano**: leitura implausível já gravada não amplia o teto.

Esse recorte é o conserto de um defeito, não um aperto de folga. O termo "já rodado" era ilimitado,
então cada leitura gravada subia o teto em mais um ano de folga — uma catraca. E como o hodômetro do
**cadastro** não passava por teto nenhum, cadastrar um veículo do ano com 9.999.999 km levava o teto
daquele chassi para além de qualquer `max:9999999`: o teto deixava de existir nas quatro superfícies
de OS, para sempre. Um número que nunca passaria na validação não pode virar o piso que amplia a
validação. O preço aceito é o veículo que roda mais de PLAUSIBILITY_KILOMETERS_PER_YEAR acima do teto
do ano **dentro do mesmo ano-calendário**: ele espera a virada do ano (que sobe o teto) ou a correção
do ano do cadastro.

O guard é **uma** implementação no serviço, com duas portas de entrada. A OS chama
`assertMaintenanceKilometers` nas quatro superfícies que gravam km (`StoreMaintenanceRequest`,
`UpdateMaintenanceRequest`, formulário do proprietário e da oficina na web); o **hodômetro do
veículo** chama `assertOdometerKilometers`, porque esse número não fica no cadastro — vira
`odometer_at_registration`, o piso de toda OS seguinte e um termo do próprio teto. Hoje estão nessa
segunda porta: cadastro e edição de veículo na web (`RegistersVehicleWithOwnership`,
`UpdatesVehicleDetails`, nos dois portais), `POST`/`PUT /api/v1/vehicles`,
`VehicleOwnershipService::registerNew` e `::claimUnclaimedWorkshopVehicle`, e
`VehicleMileageService::registerOdometer`, que é o backstop de quem gravar hodômetro por um caminho
novo — inclusive o veículo que a oficina cria pelo chassi junto com a OS
(`WorkshopVehicleRegistrar`, com a chave de erro `kilometers`). Nenhuma delas repete a regra na
validação; `max:9999999` continua lá só como limite de coluna. O teto entra na faixa que o formulário
mostra: `MaintenanceMileageContext` manda o `year` e
`resources/js/utils/maintenance-kilometers.js` espelha as duas constantes **e o recorte** — mude os
dois juntos (`.ai/rules/js.md`).

Teste que grava km alto **fixa o ano do veículo**. `VehicleFactory` sorteia
`year` entre 2010 e o ano corrente, e o teto sai desse ano: com 300.000 km o teste passava no
sorteio velho e era recusado em 2025 e 2026, ou seja, quebrava em ~12% das rodadas — foi assim que
`WorkshopSealOnThirdPartyVehicleTest` ficou intermitente depois de o teto entrar. Fixe
`'year' => now()->year - N` no factory (relativo, para não vencer com o calendário) ou mantenha o km
abaixo de 150.000, que é o teto do pior sorteio.

## Garantia emitida só acaba por escolha explícita e válida
O `$workshop` que chega ao applicator **é** a autorização: ele confere o dono do modelo, não o dono da
requisição. Quem o chama passa a oficina do portal de quem grava, nunca a citada em `workshop_id`
(`.ai/rules/policies.md`, "Garantia é promessa da oficina").

`MaintenanceWarrantyApplicator` resolve o modelo pedido **antes** de apagar a garantia que a OS já
tem, e não ao contrário. Apagar primeiro fazia um modelo que não resolve (`resolveTemplate` exige
`workshop_id` + escopo + `is_active`, enquanto a validação só exige `exists:warranty_templates,id`)
deixar a OS **sem garantia nenhuma**, com "OS atualizada." e sem erro: basta a oficina desativar o
modelo em outra aba e salvar a OS com ele selecionado. Garantia é promessa ao cliente — encerrar uma
só vale por escolha explícita e válida ("Sem garantia", ou outro modelo que existe).

Com garantia emitida em jogo, modelo que não resolve agora é 422 (`refuseWhenIssued`, chave
`general_warranty_template_id` ou `items`). Sem nada emitido, o pedido impossível continua ignorado
em silêncio e a OS fica sem garantia: é o que
`test_deactivated_general_template_cannot_be_linked_to_a_new_os` descreve, e recusar ali derrubaria a
criação inteira da OS, na web e na API (as duas chamam o applicator dentro da transação). As
garantias por item são resolvidas todas antes de qualquer gravação: resolver linha por linha deixava a
OS pela metade quando a última falhava.

A recusa só é segura porque a edição também roda em transação, na web
(`Web\Workshop\MaintenanceController::update`) e na API (`Api\MaintenanceController::update`): OS,
itens, garantias e a recomputação das datas num bloco só. Fora da transação o 422 chegava com a OS já
gravada — a data nova salva e a garantia com as datas calculadas da data antiga — e **salvar de novo não
consertava**, porque `$previousDate` já era igual à data salva e a recomputação não rodava: a janela da
garantia ficava permanentemente fora da data do serviço mostrada ao cliente. Notas fiscais e fotos
continuam **fora** da transação (decisão própria, em `.ai/rules/invoices.md`), e nenhuma das duas chega a
rodar quando a recusa sobe. Testes: `test_a_refused_edit_rolls_back_the_os_and_a_new_save_still_recomputes_the_warranty`
e `ApiMaintenanceWarrantyTest::test_a_refused_update_rolls_back_the_maintenance`.

Modelo de garantia não se edita enquanto a oficina tem garantia vigente
(`ValidatesWarrantyTemplateImmutability`, `Workshop::hasActiveWarranties`), e a comparação só aceita
valor escalar: castar para string o que veio na requisição fazia um campo travado chegando como array
emitir "Array to string conversion", que o `HandleExceptions` lança como `ErrorException` — 500 em vez
de 422, na web e na API. Mesma armadilha do recorte de gatilho por plano
(`.ai/rules/workshop-messages.md`): `after()` roda mesmo com a regra do campo já reprovada, então
nada antes dele barra o array.

## OS sem proprietário: tenant nulo, estado na própria manutenção
Uma OS que a oficina registra num veículo sem dono atual nasce com tenant_id nulo (VehicleTenantResolver não decide mais isso; OwnerlessMaintenanceService::tenantIdFor) e owner_status pending. As colunas owner_status (pending|linked|declined), attachments_status (none|pending|accepted|declined|revoked), hidden_from_public_at e owner_decided_* não são fillable: só OwnerlessMaintenanceService e MaintenanceOwnerDecisionService gravam. owner_status nulo = OS comum. Invoice e MaintenancePhoto criados voltam attachments_status a pending (nunca depois de accepted).

## Só dono comprovado decide sobre registro de oficina
MaintenanceOwnerDecisionService::decide exige propriedade verificada (ownership_verified_at, via CRLV-e) para qualquer escolha: vincular, recusar, anexar ou ocultar. Recusar apaga as notas pendentes e ocultar some com o registro para os próximos donos, e o cadastro manual no app só pelo chassi não prova nada. Sem verificação a API devolve 422 (UNVERIFIED_DECISION_MESSAGE), o recurso expõe can_decide=false e a tela mostra só "Enviar o CRLV-e".

## Forma mínima é cópia em memória
MaintenanceRedactor::redact/redactAll devolve um clone sem descrição, valores, garantias, notas e fotos (pending/declined esconde detalhes; qualquer status diferente de accepted esconde anexos) e tira as ocultas. Use em toda superfície de histórico (VehicleTimelineBuilder, x-vehicle.detail, maintenances/_detail, MaintenanceResource, PublicVehicleSearchResource, PDF). Nunca salve o clone. Só a oficina autora (workshop_id) vê tudo; quem ocultou (owner_decided_by_user_id) ainda vê a oculta.

## Arquivos enviados nunca usam o nome original no caminho
O nome que o cliente envia pode conter nome de pessoa ou CPF (LGPD). O caminho guardado no storage é aleatório (`invoices/<Str::random(40)>.pdf`, via InvoiceUploadProcessor::storeFile), só com extensão minúscula da lista permitida (pdf, xml) ou a extensão deduzida. O nome original fica apenas nas colunas `file_name`/`original_name` para exibir a quem tem acesso. Nunca monte caminho com getClientOriginalName().

**A extensão também não é do cliente: ela sai do conteúdo.** Logo, capa e avatar passam por
`App\Support\UploadedImageExtension::for`, que lê `guessExtension()` (finfo) e aceita só jpg, jpeg,
png e webp — a mesma lista do `->types([...])` das regras —, caindo em `jpg` fora dela. Use em qualquer
upload novo que monte caminho: `WorkshopLogoService`, `VehicleCoverService` (landscape e portrait),
`BlogCoverService` e `Api\ProfileController::uploadAvatar` foram os quatro que usavam
`getClientOriginalExtension() ?: 'jpg'`.

O motivo não é estética: esses caminhos são públicos e servidos direto pelo servidor web
(`asset('storage/...')`) ou pelo CDN do bucket, e nos dois a **extensão** decide o Content-Type.
`File::image()` confere o conteúdo e deixa o nome passar, então um PNG de verdade chamado
`payload.html` era aceito e gravado como `workshop-logos/1_123.html` — medido, 302 e sem erro de
validação. Servido como `text/html`, e um PNG carrega texto arbitrário depois do IEND, o navegador
executava o que estivesse lá; com a disk local isso é na origem do app, com a sessão do visitante.
`.svg` tinha o mesmo caminho. Só `.php` e parentes eram barrados, e não por nós: é o
`shouldBlockPhpUpload` que o Laravel aplica dentro de `mimes`. Testes:
`UploadedImageExtensionTest` (Feature, as quatro superfícies; Unit, o fallback).

Caminhos gravados antes disso mantêm a extensão antiga: a correção na gravação não alcança o que já
está no storage, e um `.html` lá continua saindo como `text/html`. Quem limpa é
`php artisan storage:fix-image-extensions [--dry-run] [--limit=N]`, que lê os bytes de cada caminho,
deduz a extensão com `UploadedImageExtension::forBytes` e, quando difere, grava no caminho corrigido,
confere, aponta a coluna e só então apaga o antigo — nessa ordem, para que uma falha no meio deixe a
coluna apontando para um objeto que existe. É seguro rodar de novo, não toca no que não consegue
identificar, ignora `users.avatar` com URL de provedor e nada fora do prefixo da família. Como o
backfill de variantes de foto (`.ai/rules/jobs.md`), é manual e não faz parte do deploy.
`cover_photo_thumb_path` fica de fora: a miniatura sempre nasceu `.jpg`.

## Prévia do proprietário: dono atual com posse comprovada vê os anexos antes de aceitar
`Maintenance::hidesAttachmentsFrom` não esconde mais notas e fotos de uma OS sem dono do dono atual do
veículo com a posse comprovada (`isVerifiedCurrentOwner`: `user_vehicles.is_current_owner` e
`ownership_verified_at` não nulo, no tenant dele; é a mesma noção de "comprovou a posse" do
`MaintenanceOwnerDecisionService::ownershipVerified`). Assim ele decide vincular/aceitar informado.
Continua sem ver: dono sem comprovação, ex-dono, comprador, outro tenant e visitante. Só os anexos abrem:
descrição, valores e garantias seguem na forma mínima (`hidesDetailsFrom`). `exposesAllPhotosTo` também
libera antes/durante/peça a esse dono; fora do tenant e da oficina autora só veículo + depois.
MaintenancePhotoPolicy e InvoicePolicy::view herdam a regra.

## Foto: master sem EXIF, variantes por job, arquivos juntos
Upload guarda só o **master** (lado maior até 2048px, JPEG q85, orientação do EXIF aplicada, EXIF/GPS
removidos) em `maintenance-photos/{maintenance_id}/{uuid}/master.jpg`; o original nunca é guardado. O
`ProcessMaintenancePhoto` (afterCommit) cria `thumb` (320px, WebP q70) e `display` (1280px, WebP q80) ao
lado, e preenche thumb_path, display_path, processed_at (width/height/bytes/dominant_color já vêm do
master). `MaintenancePhotoImageProcessor` usa Imagick quando a extensão existe e GD caso contrário (os
dois têm teste); sem `imagewebp` as variantes saem em JPEG. Foto antiga (arquivo solto) ganha master novo
no backfill `photos:generate-variants`; o arquivo velho **nunca é apagado** pelo backfill (decisão do dono): fica em `legacy_path`, rastreável, e qualquer limpeza futura é decisão separada e explícita (não existe comando para isso). Apagar a foto (evento `deleting` do
model) apaga o diretório inteiro e o `legacy_path`, se houver (é a vontade do usuário, não limpeza); a exclusão da OS apaga as fotos uma a uma no evento `deleting` da
`Maintenance`, porque o cascade do banco não dispara eventos. Não monte caminho de foto com o nome
enviado.
