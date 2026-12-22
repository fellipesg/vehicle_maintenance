---
paths:
  - 'app/Http/Controllers/Api/**'
  - app/Http/Controllers/Api/VehicleController.php
  - app/Http/Controllers/Api/AuthController.php
  - app/Http/Resources/Api/V1/MaintenanceResource.php
  - app/Http/Resources/Api/V1/UserResource.php
  - app/Http/Resources/Api/V1/WorkshopResource.php
  - app/Support/Workshop/WorkshopStatusVisibility.php
  - app/Support/Maintenance/MaintenancePhotoUrls.php
  - app/Http/Resources/Api/V1/MaintenancePhotoResource.php
---

# Api

## Enterprise API patterns
Use ApiResponse for all JSON responses with success/data/message/errors/meta/links envelope. Use Eloquent API Resources in app/Http/Resources/Api/V1/ for explicit field exposure. Use Form Requests in app/Http/Requests/Api/V1/ instead of inline Validator. Paginate all list endpoints (per_page default 15, max 100). Enforce Sanctum abilities on protected routes via ability middleware; session-authenticated web clients bypass ability checks.

## Listagens de veículos com ?include=
Endpoints de listagem (`myVehicles`, `index`) não devem carregar `plates` nem `provenanceStripMaintenances` por padrão. Use `VehicleListIncludes` e `?include=plates,provenance_strip` quando o cliente precisar desses campos.

## iOS Sign in with Apple is required
The iOS app offers Google, Facebook, and X login, so Guideline 4.8 requires native Sign in with Apple on the same owner and lojista screens, above those buttons. POST /api/v1/auth/apple verifies the identity token (audience br.com.revisalog.app) against Apple JWKS and stores the Apple subject plus the email Apple returns, including @privaterelay.appleid.com. Do not remove the button or accept an unverified token. The App ID needs the Sign in with Apple capability.

## Login social pelo navegador desligado no app
GET /api/v1/auth/{provider}/redirect responde 200 com success=false e error_code OAUTH_NOT_CONFIGURED enquanto services.mobile_oauth_enabled (MOBILE_OAUTH_ENABLED) for false, que é o padrão. O fluxo pelo navegador nunca devolvia o login ao app (sem deep link) e o GOOGLE_REDIRECT_URI de produção era localhost:8080. O Google entra pelo login nativo: POST /api/v1/auth/google recebe o id_token do google_sign_in e o GoogleIdTokenVerifier confere assinatura (JWKS do Google), emissor, audiência (services.google.token_audiences, o cliente Web 61844221484-b7jtd51c… do projeto vehicle-maintenance-a9e32, usado como serverClientId no app), validade e email_verified. Vincula por provider_id ou e-mail, como a Apple; vincular não apaga a foto do usuário.

## Portal errado no login aponta a área certa (contrato com o app)
`POST /api/v1/login` (e `/auth/google`, `/auth/apple`) responde 403 com `error_code: WRONG_PORTAL` e
`data.portals` — `[{portal, label}]`, na ordem do hub do app — quando a senha está certa e o e-mail
não tem conta naquele portal. A `message` em inglês é a mesma de sempre, de propósito: o app 1.x
decide o que mostrar comparando essa string. E-mail sem conta nenhuma não ganha os campos novos.
Espelha o `suggested_portal` do web; o mecanismo inteiro está em `.ai/rules/identity.md`.

## Registros de oficinas (contrato com o app)
GET /api/v1/me/workshop-records?status=pending|all, POST /api/v1/maintenances/{id}/owner-decision {link, attach_files, hide_from_public}, GET /api/v1/workshop/vehicles/lookup?chassis=, POST /api/v1/workshop/vehicles, POST /api/v1/maintenances/{id}/invites/email|whatsapp, e pending_workshop_records_count em GET /api/v1/me. MaintenanceResource ganhou is_ownerless_record, owner_status (null em OS comum), attachments_status (null em OS comum) e hidden_from_public. Erros de decisão e convite voltam 422 com message em pt-BR.

## Contestar substituiu ocultar (contrato com o app)
`POST /api/v1/maintenances/{id}/dispute` contesta (corpo opcional `reason`, até 500 caracteres) e
`DELETE` retira, ambos com `ability:maintenances:write`. **Não exigem propriedade verificada**, ao
contrário de `owner-decision`: é a ação do dono sem CRLV-e, em qualquer OS de oficina, com selo ou
sem. Em registro que o próprio dono declarou volta 422 com
`MaintenanceOwnerDecisionService::NOT_DISPUTABLE_MESSAGE`.

**`hide_from_public` saiu de `owner-decision`.** O campo continua **aceito** (`nullable`) porque o app
ainda o envia — tirá-lo da validação antes de o app parar de mandar quebraria a tela —, mas mandar
`true` responde **422** com `OwnerDecisionRequest::HIDE_REMOVED_MESSAGE`, apontando a contestação.
Nunca um 200 que não grava nada, que é a armadilha registrada em "Endereço é da empresa". Ordem de
implantação: **app primeiro** (trocar o checkbox "ocultar" pela ação "contestar"), backend depois.

`WorkshopRecordResource` ganhou `disputed`, `dispute_reason` e `can_dispute`; `MaintenanceResource` e
a busca pública ganharam `disputed` (na busca pública **só** o booleano, nunca o texto do dono).
`hidden_from_public` continua no contrato, agora significando "a equipe ocultou". Atenção ao par:
`can_dispute` pode ser **true** com `can_decide` **false** — é justamente o caso que a contestação
atende, então a tela não pode esconder a ação atrás da checagem do CRLV-e.

## can_dispute vem no MaintenanceResource (contrato com o app)
Num veículo com proprietário cadastrado, a OS da oficina é **manutenção comum do histórico dele**:
nasce selada, com `owner_status` nulo, e não aparece em `GET /me/workshop-records`. É por isso que
`MaintenanceResource` carrega `disputed` e `can_dispute` — é ali que o app encontra a ação. A fila de
`workshop-records` continua existindo para o outro caso: carro que não tinha dono quando a oficina
registrou.

## O que mais mudou no contrato
`owner_status`, `is_ownerless_record` e `attachments_status` seguem como eram: não nulos só na OS de
carro que não tinha proprietário. Em carro com dono a OS da oficina nasce **selada** e sem eles — é
manutenção comum do histórico do proprietário, não item de fila.

Duas mudanças a conferir no app: (1) `POST`/`PUT /api/v1/maintenances` recusam `maintenance_date`
futura com 422 (`before_or_equal:today`); (2) chegou o aviso `workshop_record_registered` na central
de notificações, que é como o dono sabe que uma oficina escreveu no carro dele.

## Oficina em análise só lê pela API (contrato com o app)
A oficina em análise (`workshops.status`, ver `.ai/rules/garage.md`) responde 403 em qualquer método
de escrita da API, com `message` em inglês no envelope, igual à loja em análise: o app precisa mostrar
a espera em vez de parecer quebrado.

O 403 é o tratamento reativo — a pessoa só descobre a espera depois de preencher a OS inteira —,
então a situação da análise também **vem no corpo**, com o mesmo vocabulário de
`App\Enums\WorkshopStatus` e do admin (`pending` | `approved` | `rejected`), em duas chaves:
`workshop_status` no `UserResource` (`GET /api/v1/me`, login e cadastro, que é o que o app guarda) e
`status` no `WorkshopResource`. **`workshop_status` null é "conta de oficina que ainda não cadastrou
a oficina"**, caso em que o portão deixa passar de propósito (não há o que conferir), e não "pode
escrever": a chave existe com null justamente para o app não confundir esse estado com a ausência da
chave.

As duas chaves só existem para a conta dona da oficina e para o admin, e a régua mora num lugar só,
`App\Support\Workshop\WorkshopStatusVisibility` — não repita a condição no resource. O
`WorkshopResource` é o motivo de a régua não ser opcional: ele é **também** o diretório público
(`GET /api/v1/workshops` e `/workshops/{id}` ficam fora do `auth:sanctum`, então o leitor é lido no
guard com `viewerOf`) e viaja **aninhado** em `MaintenanceResource` como autor (`workshop`) e como
selador (`verified_workshop`) de uma OS, onde quem lê é o proprietário do veículo — e o
`UserResource` do autor da OS também chega lá (`MaintenanceController` carrega `user.workshop`). A
situação é a resposta da equipe sobre o cadastro daquela empresa, não dado de diretório. A
comparação é por `workshops.user_id`, e não por `tenant_id` como na `WorkshopPolicy`, porque dois
nulos ficariam iguais. `tests/Feature/Api/WorkshopReviewStatusApiTest.php` guarda os dois lados; o
portão em si continua em `tests/Feature/WorkshopApprovalGateTest.php`.

O 403 vale só para o domínio: logout, `/me` (inclusive `DELETE /me`), sino e `/fcm-tokens` seguem
abertos para loja e oficina em análise ou recusadas (ver `.ai/rules/garage.md`, "O que é só da
conta fica fora do portão, por rota").

`GET /api/v1/workshops` é diretório, então não lista oficina **recusada**
(`Workshop::scopeListedPublicly`, .ai/rules/garage.md); `GET /api/v1/workshops/{id}` continua
resolvendo qualquer uma, porque o nome precisa aparecer na OS que ela já registrou.

## Endereço é da empresa, não da conta (contrato com o app)
A conta não tem endereço na web: `/conta` edita só nome, e-mail, senha e telefone, nos quatro
portais. Quem tem endereço é a loja (`garages`, em "Minha loja") e a oficina (`workshops`, em "Minha
oficina"), e é de lá que sai o que o proprietário de um veículo em consignação vê
(`User::storeIdentity()`). Não faça `storeIdentity()` cair no endereço da conta quando o da loja
está vazio: o e-mail fala em nome da loja e mostraria o endereço de outro lugar.

As colunas de endereço em `users` continuam existindo para o **proprietário**: `GET /api/v1/me` e
`PUT /api/v1/me` as expõem, o app as edita em "Meus Dados", `geo:geocode-addresses` as geocodifica e
o mapa `admin.maps.users` as mostra. As duas últimas filtram `user_type = 'user'`: em conta de
garagem ou de oficina o mesmo dado é escrito e exibido em lugar nenhum, e geocodificá-lo só gastaria
chamada do Nominatim. A decisão é que a seção Endereço de "Meus Dados" sai do app para essas duas, e
esse tipo de edição acontece só na web.

Ordem obrigatória ao executar: **app primeiro, backend depois**. Tirar os campos de
`UpdateProfileRequest` ou de `UserResource` antes de o app parar de enviá-los faz a tela "salvar" sem
gravar nada, em silêncio. Enquanto o app não soltar a versão sem a seção, a API continua aceitando.

## Foto de manutenção: URL temporária só depois da policy, nunca o caminho do storage
`MaintenancePhotoResource` não devolve `path`, `thumb_path` nem `display_path`. Devolve `url` (a rota
autorizada `api.maintenance-photos.show`, `ability:maintenances:read`, `Gate::authorize('view', $photo)`,
mantida por compatibilidade) e `variants` {thumb, display, master}: URLs temporárias geradas por
`MaintenancePhotoUrls` **somente** quando o leitor passa a `MaintenancePhotoPolicy::view` (o resource
checa com o Gate, uma vez por OS e requisição; só a linha do tempo, que já aplicou viewFullHistory,
MaintenanceRedactor e `hidesAttachmentsFrom`, passa `forViewer($viewer, authorized: true)`). Não volte a
expor `AppStorage::url($photo->path)` nem o caminho: no disco público o arquivo abre sem token e a URL
assinada do S3/R2 é compartilhável até expirar.

- **Vida e janelas.** TTL de 10 minutos com a expiração arredondada para janelas fixas:
  `floor(agora/600)*600 + 1200` (`MaintenancePhotoUrls::expiresAt`). Requisições na mesma janela recebem
  a mesma URL, então a resposta da linha do tempo não muda a cada chamada (cache/ETag do app seguem
  devolvendo 304). O S3/R2 grava o horário da assinatura (X-Amz-Date) na URL, que mudaria a cada chamada;
  por isso as URLs de cada foto e janela ficam no cache da aplicação (uma leitura por foto). `expires_at`
  (ISO 8601) acompanha as variantes. Foto ainda sem processar (ou antiga) devolve a URL do original em
  `thumb` e `display`, com `processed: false`.
- **Disco local** (desenvolvimento e testes): `Storage::disk('public')->buildTemporaryUrlsUsing()`
  (AppServiceProvider, e de novo em `MaintenancePhotoUrls` porque `Storage::fake` troca a instância)
  aponta para `GET /api/v1/maintenance-photo-files/{photo}/{variant}` (`signed`, sem auth:sanctum),
  que vale por uma foto e uma variante e serve pelo `MaintenancePhotoFileResponse`.
- **Nada de redirect 302** do endpoint autorizado para a URL do storage: o HttpClient do Dart pode
  reenviar o `Authorization` no redirect e o S3/R2 recusa dois mecanismos de autenticação.
- Também saem `width`, `height` (do master), `dominant_color` (hex, para o placeholder) e `processed`.
- Linha do tempo (`GET /vehicles/{id}/timeline`) e detalhe/lista da OS trazem `photos_count`,
  `photos_locked` e, na linha do tempo, `photo_preview` (até 2, no formato do resource). Bloqueada
  (anexos de OS sem dono que o leitor não vê): `photos_count` é o total, `photos_locked` true e a prévia
  vazia. Liberada: a contagem é só do que o leitor enxerga (fora do tenant e da oficina autora, veículo
  + depois). As fotos vêm numa query por linha do tempo (sem N+1; há teste que compara a contagem de
  queries).
- A URL assinada de uma foto continua abrindo até expirar (no máximo 20 minutos) mesmo se a OS for
  oculta ou o aceite revogado depois; é o preço da janela estável.

**Exceção: a busca pública segue com a URL do storage.** `PublicVehicleSearchResource` (de
`GET /api/v1/vehicles/search/{identifier}`, sem middleware de autenticação) mantém `photos[].url` em
`$photo->url`. A busca por placa é aberta, lá só entram as fotos públicas (`isPublicVisible()`, veículo
+ depois) e a rota autorizada responderia 403 a quem só buscou a placa. É a mesma exceção que o
`x-provenance-card` tem na web (registrada em `.ai/rules/views.md`). Se um dia essa lista precisar de
foto não pública, a rota não serve: o caminho é uma URL assinada de vida curta só para ela.

## DELETE /api/v1/me pede a senha atual (contrato com o app)
O endpoint passou a exigir `current_password` no corpo e responde 422 sem ele. Isso **quebra o app
Flutter atual**, que manda o DELETE vazio: implante junto com a versão do app que pede a senha, na
ordem app primeiro, backend depois. Conta que entra só por Google/Apple não tem senha para digitar
e usa o link assinado de `/excluir-conta`; a mensagem do 422 traz essa URL. Os detalhes da decisão,
o que a exclusão apaga e o que fica estão em `.ai/rules/user.md`.

## Garantia no POST /maintenances só sai do portal da oficina
`general_warranty_template_id` e `items.*.warranty_template_id` são aceitos de qualquer conta (o app
manda o corpo inteiro), mas o `store` só aplica modelo quando quem grava é o portal da oficina, como o
`update` já fazia. Proprietário ou lojista que declara a OS citando uma oficina recebe 201 com
`general_warranty` nulo e nenhuma garantia gravada: a regra e o porquê estão em `.ai/rules/policies.md`,
"Garantia é promessa da oficina".

## Nota fiscal no store e no update da OS
`POST` e `PUT /api/v1/maintenances/{id}` recebem `invoices` (array, teto de
`InvoiceFile::MAX_FILES_PER_REQUEST`) e anexam pelo `InvoiceUploadProcessor`. O `PUT` acrescenta às notas
que a OS já tem; sem a chave, a lista fica intacta. Quem lê o envelope encontra `parsed_items_count`,
`parse_warnings` e, só no `PUT`, `invoice_failures` com os nomes do que não foi anexado (lá a OS editada
já está commitada e não volta atrás). O porquê da ordem e da limpeza de arquivo órfão está em
"No store da API é transação; no update, não", em `.ai/rules/invoices.md`. Anexar por fora continua
sendo `POST /api/v1/invoices/upload`, que pede `ability:invoices:write` e `invoice_type`.

## Preferência de fotos no PDF: GET/PUT /api/v1/me
`export_include_photos` (true | false | null) vem em UserResource, logo em GET /api/v1/me, login e PUT /api/v1/me. Nulo = o proprietário nunca respondeu (o app pergunta uma vez). O PUT aceita só esse campo (`sometimes|boolean`, `name` também é `sometimes`, então atualização parcial funciona) e recusa null e texto com 422. Só vale para a conta de proprietário; o PDF consulta a preferência do dono ATUAL do veículo (.ai/rules/pdfs.md). Na web é o cartão "PDF do histórico" em /conta (PUT /conta/preferencias, só `user.type:user`).

## Fotos só para quem tem o recurso ligado
Sem as fotos das manutenções na conta (flag por conta, features.md): POST /maintenances/{m}/photos responde 403; MaintenanceResource devolve `photos` vazio, `photos_count` 0 e `photos_locked` false (o campo continua existindo); a linha do tempo devolve `photos_count` 0, `photos_locked` false e `photo_preview` vazio; as rotas autorizadas respondem 403 e nenhuma URL assinada é emitida (uma URL já emitida vale até expirar, no máximo 20 minutos, porque a rota assinada não tem usuário). `attachments.photos` dos registros de oficina vira 0. A busca pública por placa (GET /vehicles/search/{identifier}) é a exceção documentada: segue com as fotos públicas, com ou sem o recurso.

`GET /api/v1/me`, login e cadastro trazem `features: {"maintenance_photos": true|false}` em UserResource (só na própria conta, nunca no autor de uma OS aninhada), para o app esconder a interface. `export_include_photos` continua no payload, mas o PUT /me o recusa com 422 quando a conta não tem o recurso.

## Cadastro pelo CRLV-e no app (contrato com o app)
`POST /api/v1/vehicles/crlv` (multipart `crlv`, `throttle:uploads`) lê o PDF e responde `mode`
(`new` | `claim` | `linked`), `ownership` (`owner` | `consignment`), `crlv_verification_token`,
`vehicle` (os campos lidos, **sem** nome nem CPF/CNPJ do titular) e `existing_vehicle` (marca, modelo,
ano e contagens, sem identificadores). A leitura fica no cache por 30 minutos, presa à conta
(`App\Services\Crlv\CrlvApiImportStore`): é o `crlv_verification` do site sem sessão. O app nunca
reenvia os dados do documento como prova; só o token.

`new` grava em `POST /api/v1/vehicles` com o token: placa e RENAVAM do formulário precisam bater com o
CRLV-e, o CRV vem só da leitura e a posse fica verificada (`registerNew`). `claim` confirma em
`POST /api/v1/vehicles/crlv/claim` (`claimExisting`, mesma prova do site). Procuração não existe no
app: `ownership: consignment` grava 422 com `VehicleCrlvMessages::POWER_OF_ATTORNEY_ON_WEB`. O token
vale uma gravação. Sem o token, `POST /vehicles` segue como cadastro manual, sem verificar a posse.
