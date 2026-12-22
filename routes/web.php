<?php

use App\Http\Controllers\Web\AboutController;
use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\AccountDeletionController;
use App\Http\Controllers\Web\Admin\BlogCategoryController as AdminBlogCategoryController;
use App\Http\Controllers\Web\Admin\BlogCommentController as AdminBlogCommentController;
use App\Http\Controllers\Web\Admin\BlogPostController as AdminBlogPostController;
use App\Http\Controllers\Web\Admin\ConsignmentController as AdminConsignmentController;
use App\Http\Controllers\Web\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Web\Admin\GarageController as AdminGarageController;
use App\Http\Controllers\Web\Admin\MaintenanceController as AdminMaintenanceController;
use App\Http\Controllers\Web\Admin\MaintenancePhotosFeatureController as AdminMaintenancePhotosFeatureController;
use App\Http\Controllers\Web\Admin\MapController as AdminMapController;
use App\Http\Controllers\Web\Admin\OutreachController as AdminOutreachController;
use App\Http\Controllers\Web\Admin\UserController as AdminUserController;
use App\Http\Controllers\Web\Admin\VehicleBrandController as AdminVehicleBrandController;
use App\Http\Controllers\Web\Admin\VehicleController as AdminVehicleController;
use App\Http\Controllers\Web\Admin\VehicleInspectionController as AdminVehicleInspectionController;
use App\Http\Controllers\Web\Admin\VehicleInspectionsFeatureController as AdminVehicleInspectionsFeatureController;
use App\Http\Controllers\Web\Admin\VehicleModelController as AdminVehicleModelController;
use App\Http\Controllers\Web\Admin\WorkshopController as AdminWorkshopController;
use App\Http\Controllers\Web\AdsTxtController;
use App\Http\Controllers\Web\Auth\PasswordResetController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\BlogCommentController;
use App\Http\Controllers\Web\BlogController;
use App\Http\Controllers\Web\BlogFeedController;
use App\Http\Controllers\Web\ComparisonController;
use App\Http\Controllers\Web\ConsignmentOwnerController;
use App\Http\Controllers\Web\ContactController;
use App\Http\Controllers\Web\CspReportController;
use App\Http\Controllers\Web\Garage\DashboardController as GarageDashboardController;
use App\Http\Controllers\Web\Garage\MaintenanceController as GarageMaintenanceController;
use App\Http\Controllers\Web\Garage\ProfileController as GarageProfileController;
use App\Http\Controllers\Web\Garage\VehicleController as GarageVehicleController;
use App\Http\Controllers\Web\HomeController;
use App\Http\Controllers\Web\InspectionReportController;
use App\Http\Controllers\Web\InvoiceDownloadController;
use App\Http\Controllers\Web\LegalController;
use App\Http\Controllers\Web\LlmsTxtController;
use App\Http\Controllers\Web\MaintenanceInviteController;
use App\Http\Controllers\Web\MaintenancePhotoController;
use App\Http\Controllers\Web\NotificationController;
use App\Http\Controllers\Web\OutreachController;
use App\Http\Controllers\Web\PublicVehicleController;
use App\Http\Controllers\Web\SentryWebhookController;
use App\Http\Controllers\Web\SignupController;
use App\Http\Controllers\Web\SitemapController;
use App\Http\Controllers\Web\User\DashboardController as UserDashboardController;
use App\Http\Controllers\Web\User\InspectionDisputeController as UserInspectionDisputeController;
use App\Http\Controllers\Web\User\MaintenanceController as UserMaintenanceController;
use App\Http\Controllers\Web\User\VehicleController as UserVehicleController;
use App\Http\Controllers\Web\User\VehiclePdfExportDownloadController;
use App\Http\Controllers\Web\User\WorkshopDirectoryController;
use App\Http\Controllers\Web\User\WorkshopRecordController as UserWorkshopRecordController;
use App\Http\Controllers\Web\Workshop\DashboardController as WorkshopDashboardController;
use App\Http\Controllers\Web\Workshop\InspectionController as WorkshopInspectionController;
use App\Http\Controllers\Web\Workshop\MaintenanceController as WorkshopMaintenanceController;
use App\Http\Controllers\Web\Workshop\MaintenanceInviteController as WorkshopMaintenanceInviteController;
use App\Http\Controllers\Web\Workshop\MessageTemplateController as WorkshopMessageTemplateController;
use App\Http\Controllers\Web\Workshop\ProfileController as WorkshopProfileController;
use App\Http\Controllers\Web\Workshop\ReviewController as WorkshopReviewController;
use App\Http\Controllers\Web\Workshop\WarrantyTemplateController as WorkshopWarrantyTemplateController;
use App\Http\Controllers\Web\WorkshopLandingController;
use App\Http\Controllers\Web\WorkshopMessageOptOutController;
use App\Http\Controllers\Web\WorkshopSignupController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/termos', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacidade', [LegalController::class, 'privacy'])->name('legal.privacy');
// O que a equipe remove do histórico, a pedido de quem, e quantos registros saíram nos últimos 12
// meses. Página pública e indexável: política não declarada é lida como política arbitrária.
Route::get('/politica-de-remocao', [LegalController::class, 'removals'])->name('legal.removals');
Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/feed', BlogFeedController::class)->name('blog.feed');
Route::get('/blog/categoria/{category}', [BlogController::class, 'category'])->name('blog.category');
Route::get('/blog/{post}', [BlogController::class, 'show'])->name('blog.show');
Route::get('/blog/{post}/comentar/{destination}', [BlogCommentController::class, 'enter'])
    ->whereIn('destination', ['entrar', 'criar-conta'])
    ->middleware('noindex')
    ->name('blog.comments.enter');
Route::post('/blog/{post}/comentarios', [BlogCommentController::class, 'store'])
    ->middleware(['auth', 'throttle:blog-comments'])
    ->name('blog.comments.store');
Route::delete('/blog/comentarios/{comment}', [BlogCommentController::class, 'destroy'])
    ->middleware('auth')
    ->name('blog.comments.destroy');
// Violações de CSP: o navegador manda sem sessão e sem token, e repete por recurso bloqueado,
// então o balde é largo e a rota só grava no log. Ver config/security.php.
Route::post('/csp-report', CspReportController::class)
    ->middleware('throttle:csp-report')
    ->name('csp-report');
// Webhook do Sentry (Internal Integration): autenticado pela assinatura HMAC, sem CSRF.
Route::post('/webhooks/sentry', SentryWebhookController::class)->middleware('throttle:60,1')->name('webhooks.sentry');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/llms.txt', LlmsTxtController::class)->name('llms');
Route::get('/ads.txt', AdsTxtController::class)->name('ads.txt');
Route::get('/sobre', AboutController::class)->name('about');
Route::get('/contato', [ContactController::class, 'show'])->name('contact.show');
Route::get('/para-oficinas', WorkshopLandingController::class)->name('workshops.landing');
Route::get('/o/{token}', [OutreachController::class, 'click'])->middleware('throttle:search')->name('outreach.click');
Route::middleware('signed')->group(function () {
    Route::get('/descadastrar/{token}', [OutreachController::class, 'showUnsubscribe'])->name('outreach.unsubscribe.show');
    Route::post('/descadastrar/{token}', [OutreachController::class, 'unsubscribe'])->name('outreach.unsubscribe.perform');
});
// Convite que a oficina manda ao cliente de um carro sem proprietário (WhatsApp ou e-mail).
Route::middleware('signed')->group(function () {
    Route::get('/convite/descadastrar', [MaintenanceInviteController::class, 'showUnsubscribe'])->name('invites.unsubscribe.show');
    Route::post('/convite/descadastrar', [MaintenanceInviteController::class, 'unsubscribe'])->name('invites.unsubscribe.perform');
});
// Descadastro das mensagens que a oficina manda ao dono do veículo (WorkshopFollowUpNotification).
Route::middleware('signed')->group(function () {
    Route::get('/oficinas/descadastrar', [WorkshopMessageOptOutController::class, 'show'])->name('workshops.messages.unsubscribe.show');
    Route::post('/oficinas/descadastrar', [WorkshopMessageOptOutController::class, 'unsubscribe'])->name('workshops.messages.unsubscribe.perform');
});
Route::get('/convite/{token}', [MaintenanceInviteController::class, 'show'])
    ->middleware('throttle:search')
    ->name('invites.show');
Route::post('/contato', [ContactController::class, 'store'])
    ->middleware('throttle:contact')
    ->name('contact.store');
// Exclusão de conta pedida de fora do app: o Google Play exige o link na ficha da loja, acessível
// a quem não tem (ou já desinstalou) o aplicativo. Quem confirma é a caixa de e-mail da conta.
Route::get('/excluir-conta', [AccountDeletionController::class, 'show'])->name('account-deletion.show');
Route::post('/excluir-conta', [AccountDeletionController::class, 'request'])
    ->middleware('throttle:account-deletion')
    ->name('account-deletion.request');
Route::middleware('signed')->group(function () {
    Route::get('/excluir-conta/confirmar/{user}', [AccountDeletionController::class, 'confirm'])
        ->name('account-deletion.confirm');
    Route::delete('/excluir-conta/confirmar/{user}', [AccountDeletionController::class, 'destroy'])
        ->name('account-deletion.destroy');
});
// Resposta do proprietário de um veículo em consignação, pelo link do e-mail: liberar o histórico
// anterior ou contestar. Sem login de propósito — o dono do carro consignado quase nunca tem conta.
Route::prefix('consignacao')->name('consignments.owner.')->middleware('throttle:search')->group(function () {
    Route::get('/{token}', [ConsignmentOwnerController::class, 'show'])->name('show');
    Route::post('/{token}/liberar-historico', [ConsignmentOwnerController::class, 'approveHistory'])->name('approve');
    Route::post('/{token}/contestar', [ConsignmentOwnerController::class, 'dispute'])->name('dispute');
});

// Conferência pública do Selo da oficina: o campo para digitar o código (/verificar) e a página do QR (/v/).
Route::get('/melhor-app-historico-manutencao-carro', ComparisonController::class)->name('guides.comparison');
Route::get('/verificar', [\App\Http\Controllers\Web\PublicVerificationController::class, 'lookup'])
    ->middleware('throttle:search')
    ->name('verification.lookup');
Route::get('/v/{code}', [\App\Http\Controllers\Web\PublicVerificationController::class, 'show'])
    ->middleware('throttle:search')
    ->name('verification.show');
Route::get('/v/{code}/sou-o-dono', [\App\Http\Controllers\Web\PublicVerificationController::class, 'startOwnerSignup'])
    ->middleware('throttle:search')
    ->name('verification.claim');

// Conferência pública do laudo de vistoria cautelar. Irmã de /v/{código} e com o mesmo balde: é o
// que o comprador abre com o carro na frente. O código entra pelo mesmo campo (/verificar).
Route::get('/laudo/{code}', [\App\Http\Controllers\Web\PublicInspectionController::class, 'show'])
    ->middleware('throttle:search')
    ->name('inspections.public');

// Fora do `guest`: quem pede o link em "Minha conta" abre o e-mail no mesmo navegador, já logado, e o
// `guest` o mandaria para o Início sem criar a senha. Quem autoriza aqui é o token do link.
Route::middleware('noindex')->group(function () {
    Route::get('/redefinir-senha/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/redefinir-senha', [PasswordResetController::class, 'update'])->name('password.update');
});

Route::middleware('guest')->group(function () {
    Route::middleware('noindex')->group(function () {
        Route::get('/login', [AuthController::class, 'showLoginHub'])->name('login');
        Route::get('/login/admin', fn () => app(AuthController::class)->showLogin('admin'))->name('login.admin');
        Route::get('/login/lojista', fn () => app(AuthController::class)->showLogin('lojista'))->name('login.lojista');
        Route::get('/login/usuario', fn () => app(AuthController::class)->showLogin('usuario'))->name('login.usuario');
        Route::get('/login/oficina', fn () => app(AuthController::class)->showLogin('oficina'))->name('login.oficina');
        Route::post('/login/{portal}', [AuthController::class, 'login'])
            ->whereIn('portal', ['admin', 'lojista', 'usuario', 'oficina'])
            ->middleware('throttle:auth-web')
            ->name('login.submit');
        // Google e Apple: o botão entrega o token no navegador e a tela o posta aqui, na mesma
        // origem e com CSRF. O Painel admin fica de fora — entra só por senha.
        Route::post('/login/{portal}/google', [AuthController::class, 'loginWithGoogle'])
            ->whereIn('portal', ['lojista', 'usuario', 'oficina'])
            ->middleware('throttle:auth-web')
            ->name('login.google');
        Route::post('/login/{portal}/apple', [AuthController::class, 'loginWithApple'])
            ->whereIn('portal', ['lojista', 'usuario', 'oficina'])
            ->middleware('throttle:auth-web')
            ->name('login.apple');
        Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-web');

        // Cadastro em etapas: perfil e e-mail, senha, dados do perfil. O balde é o `signup`, e não
        // o `auth-web`: a etapa 1 é um oráculo de "este e-mail tem conta?" e a etapa 2 é tentativa
        // de senha de uma conta que já existe — limites diferentes, e nenhum deles pode gastar a
        // cota de login de quem só está se cadastrando (App\Providers\AppServiceProvider).
        Route::get('/cadastro', [SignupController::class, 'start'])->name('signup.start');
        Route::post('/cadastro', [SignupController::class, 'storeProfile'])
            ->middleware('throttle:signup')
            ->name('signup.profile');

        Route::middleware('signup.step:started')->group(function (): void {
            Route::get('/cadastro/senha', [SignupController::class, 'password'])->name('signup.password');
            Route::post('/cadastro/senha', [SignupController::class, 'storePassword'])
                ->middleware('throttle:signup')
                ->name('signup.password.store');
        });

        Route::middleware('signup.step:password')->group(function (): void {
            Route::get('/cadastro/dados', [SignupController::class, 'details'])->name('signup.details');
            Route::post('/cadastro/dados', [SignupController::class, 'storeDetails'])
                ->middleware('throttle:signup')
                ->name('signup.details.store');
        });

        // Recuperação de senha (Password broker). O limite de tentativas fica no controller, com aviso em pt-BR.
        Route::get('/esqueci-senha', [PasswordResetController::class, 'create'])->name('password.request');
        Route::post('/esqueci-senha', [PasswordResetController::class, 'store'])->name('password.email');
    });

    // Landing de aquisição: continua indexável. O noindex fica só nas telas de conta.
    Route::get('/para-oficinas/cadastro', [WorkshopSignupController::class, 'show'])->name('workshops.signup');
    Route::post('/para-oficinas/cadastro', [WorkshopSignupController::class, 'store'])
        ->middleware('throttle:auth-web')
        ->name('workshops.signup.store');
});

Route::middleware(['auth', 'noindex'])->group(function () {
    // Busca por identificador de quem está logado: mesmo balde da etapa 1 da OS, pela conta. No
    // `search` (por IP) a cota do portal era gasta por visitante da mesma rede.
    Route::get('/buscar-veiculo', [PublicVehicleController::class, 'search'])
        ->middleware('throttle:account-vehicle-search')
        ->name('vehicle.search');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Nota fiscal de uma manutenção: mesma rota para Proprietário, Lojista e Oficina; quem pode
    // abrir é a InvoicePolicy::view, não quem tiver o link do arquivo.
    Route::get('/notas-fiscais/{invoice}', InvoiceDownloadController::class)
        ->whereNumber('invoice')
        ->name('invoices.show');

    // PDF do laudo de uma vistoria cautelar: mesma rota para Proprietário, Lojista e Oficina; quem
    // pode abrir é a VehicleInspectionPolicy::viewReport (= showsFullReportTo, a mesma pergunta da
    // redação), não quem tiver o link do arquivo.
    Route::get('/laudos/{inspection}', InspectionReportController::class)
        ->whereNumber('inspection')
        ->name('inspections.report');

    // Foto de uma manutenção: mesma rota para Proprietário, Lojista e Oficina; quem pode abrir é a
    // MaintenancePhotoPolicy::view, não quem tiver o link do arquivo.
    Route::get('/fotos-manutencao/{photo}', MaintenancePhotoController::class)
        ->whereNumber('photo')
        ->name('maintenance-photos.show');

    Route::get('/notificacoes', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notificacoes/{notification}/lida', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notificacoes/lidas', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');

    Route::get('/conta', [AccountController::class, 'edit'])->name('account.edit');
    Route::put('/conta', [AccountController::class, 'update'])
        ->middleware('throttle:6,1,account-update')
        ->name('account.update');
    Route::put('/conta/preferencias', [AccountController::class, 'updatePreferences'])
        ->middleware('user.type:user')
        ->name('account.preferences');
    Route::put('/conta/senha', [AccountController::class, 'updatePassword'])
        ->middleware('throttle:6,1')
        ->name('account.password');
    Route::post('/conta/senha/link', [AccountController::class, 'sendPasswordLink'])
        ->middleware('throttle:account-password-link')
        ->name('account.password-link');
    Route::delete('/conta', [AccountController::class, 'destroy'])
        ->middleware('throttle:6,1')
        ->name('account.destroy');

    Route::prefix('usuario')->middleware('user.type:user')->name('user.')->group(function () {
        Route::get('/dashboard', [UserDashboardController::class, 'index'])->name('dashboard');
        Route::get('/veiculos', [UserVehicleController::class, 'index'])->name('vehicles.index');
        Route::get('/veiculos/novo', [UserVehicleController::class, 'create'])->name('vehicles.create');
        Route::post('/veiculos/importar-crlv', [UserVehicleController::class, 'importCrlv'])
            ->middleware('throttle:uploads')
            ->name('vehicles.import-crlv');
        Route::get('/veiculos/importar-crlv/preview', [UserVehicleController::class, 'previewCrlvImport'])->name('vehicles.import.preview');
        Route::get('/veiculos/vincular', [UserVehicleController::class, 'showClaimForm'])->name('vehicles.claim');
        Route::post('/veiculos/vincular/crlv', [UserVehicleController::class, 'importCrlvForClaim'])
            ->middleware('throttle:uploads')
            ->name('vehicles.claim.import-crlv');
        Route::get('/veiculos/vincular/preview', [UserVehicleController::class, 'previewCrlvClaim'])->name('vehicles.claim.preview');
        Route::post('/veiculos/vincular', [UserVehicleController::class, 'claim'])->name('vehicles.claim.store');
        Route::get('/veiculos/consignacao', [UserVehicleController::class, 'showConsignmentForm'])->name('vehicles.consignment');
        Route::post('/veiculos/consignacao', [UserVehicleController::class, 'storeConsignment'])
            ->middleware('throttle:uploads')
            ->name('vehicles.consignment.store');
        Route::delete('/veiculos/consignacao', [UserVehicleController::class, 'cancelConsignment'])->name('vehicles.consignment.cancel');
        Route::post('/veiculos', [UserVehicleController::class, 'store'])->name('vehicles.store');
        Route::get('/veiculos/{vehicle}', [UserVehicleController::class, 'show'])->name('vehicles.show');
        Route::get('/veiculos/{vehicle}/editar', [UserVehicleController::class, 'edit'])->name('vehicles.edit');
        Route::post('/veiculos/{vehicle}/importar-crlv', [UserVehicleController::class, 'importCrlvForEdit'])
            ->middleware('throttle:uploads')
            ->name('vehicles.import-crlv.edit');
        Route::put('/veiculos/{vehicle}', [UserVehicleController::class, 'update'])
            ->middleware('throttle:uploads')
            ->name('vehicles.update');
        Route::get('/veiculos/{vehicle}/capas', [UserVehicleController::class, 'editCovers'])->name('vehicles.covers');
        Route::put('/veiculos/{vehicle}/capas', [UserVehicleController::class, 'updateCovers'])
            ->middleware('throttle:uploads')
            ->name('vehicles.covers.update');
        Route::post('/veiculos/{vehicle}/pdf', [UserVehicleController::class, 'exportPdf'])->name('vehicles.export-pdf');
        Route::get('/exportacoes-pdf/{export}/baixar', [VehiclePdfExportDownloadController::class, 'redirectToNamedFile'])
            ->name('vehicle-pdf-exports.redirect');
        Route::get('/exportacoes-pdf/{export}/{filename}', [VehiclePdfExportDownloadController::class, 'download'])
            ->where('filename', '[A-Za-z0-9._-]+\.pdf')
            ->name('vehicle-pdf-exports.download');
        Route::get('/manutencoes', [UserMaintenanceController::class, 'index'])->name('maintenances.index');
        Route::get('/manutencoes/nova', [UserMaintenanceController::class, 'create'])->name('maintenances.create');
        // Store/update aceitam nota fiscal (InvoiceFile lê o arquivo inteiro), então entram no
        // mesmo balde 'uploads' das rotas de upload da oficina e da API.
        Route::post('/manutencoes', [UserMaintenanceController::class, 'store'])
            ->middleware('throttle:uploads')
            ->name('maintenances.store');
        Route::get('/manutencoes/{maintenance}', [UserMaintenanceController::class, 'show'])
            ->whereNumber('maintenance')
            ->name('maintenances.show');
        // Só manutenções declaradas: a MaintenancePolicy barra as que têm Selo da oficina.
        Route::get('/manutencoes/{maintenance}/editar', [UserMaintenanceController::class, 'edit'])
            ->whereNumber('maintenance')
            ->name('maintenances.edit');
        Route::put('/manutencoes/{maintenance}', [UserMaintenanceController::class, 'update'])
            ->whereNumber('maintenance')
            ->middleware('throttle:uploads')
            ->name('maintenances.update');
        Route::delete('/manutencoes/{maintenance}', [UserMaintenanceController::class, 'destroy'])
            ->whereNumber('maintenance')
            ->name('maintenances.destroy');
        Route::get('/oficinas', [WorkshopDirectoryController::class, 'index'])->name('workshops.index');
        Route::get('/registros-de-oficinas', [UserWorkshopRecordController::class, 'index'])->name('workshop-records.index');
        Route::post('/registros-de-oficinas/{maintenance}', [UserWorkshopRecordController::class, 'decide'])
            ->whereNumber('maintenance')
            ->name('workshop-records.decide');
        // Contestar não exige CRLV-e: é a ação do dono sem o documento (ver o docblock de
        // MaintenanceOwnerDecisionService::dispute).
        //
        // As quatro rotas de contestação (OS e laudo) entram no balde `owner-disputes`, por conta:
        // contestar manda e-mail para a caixa da oficina, e rota que dispara e-mail tem balde
        // próprio (.ai/rules/abuse-guards.md). Um balde para as duas áreas de propósito — é a mesma
        // política, como em `account-vehicle-search`.
        Route::post('/registros-de-oficinas/{maintenance}/contestar', [UserWorkshopRecordController::class, 'dispute'])
            ->whereNumber('maintenance')
            ->middleware('throttle:owner-disputes')
            ->name('workshop-records.dispute');
        Route::delete('/registros-de-oficinas/{maintenance}/contestar', [UserWorkshopRecordController::class, 'withdrawDispute'])
            ->whereNumber('maintenance')
            ->middleware('throttle:owner-disputes')
            ->name('workshop-records.dispute.withdraw');

        // Contestar um laudo é a resposta do dono a uma afirmação sobre o carro dele, e sai da aba
        // Vistorias da ficha — é lá que ele encontra o laudo. Como na OS, não exige CRLV-e
        // (App\Services\Inspection\InspectionDisputeService).
        Route::post('/vistorias/{inspection}/contestar', [UserInspectionDisputeController::class, 'store'])
            ->whereNumber('inspection')
            ->middleware('throttle:owner-disputes')
            ->name('inspections.dispute');
        Route::delete('/vistorias/{inspection}/contestar', [UserInspectionDisputeController::class, 'destroy'])
            ->whereNumber('inspection')
            ->middleware('throttle:owner-disputes')
            ->name('inspections.dispute.withdraw');
    });

    Route::prefix('garagem')->middleware(['user.type:garage', 'garage.approved'])->name('garage.')->group(function () {
        Route::get('/dashboard', [GarageDashboardController::class, 'index'])->name('dashboard');
        Route::get('/minha-loja', [GarageProfileController::class, 'show'])->name('profile.show');
        Route::put('/minha-loja', [GarageProfileController::class, 'update'])->name('profile.update');
        Route::get('/estoque', [GarageVehicleController::class, 'index'])->name('vehicles.index');
        Route::get('/estoque/novo', [GarageVehicleController::class, 'create'])->name('vehicles.create');
        Route::post('/estoque/importar-crlv', [GarageVehicleController::class, 'importCrlv'])
            ->middleware('throttle:uploads')
            ->name('vehicles.import-crlv');
        Route::get('/estoque/importar-crlv/preview', [GarageVehicleController::class, 'previewCrlvImport'])->name('vehicles.import.preview');
        Route::get('/estoque/vincular', [GarageVehicleController::class, 'showClaimForm'])->name('vehicles.claim');
        Route::post('/estoque/vincular/crlv', [GarageVehicleController::class, 'importCrlvForClaim'])
            ->middleware('throttle:uploads')
            ->name('vehicles.claim.import-crlv');
        Route::get('/estoque/vincular/preview', [GarageVehicleController::class, 'previewCrlvClaim'])->name('vehicles.claim.preview');
        Route::post('/estoque/vincular', [GarageVehicleController::class, 'claim'])->name('vehicles.claim.store');
        Route::get('/estoque/consignacao', [GarageVehicleController::class, 'showConsignmentForm'])->name('vehicles.consignment');
        Route::post('/estoque/consignacao', [GarageVehicleController::class, 'storeConsignment'])
            ->middleware('throttle:uploads')
            ->name('vehicles.consignment.store');
        Route::delete('/estoque/consignacao', [GarageVehicleController::class, 'cancelConsignment'])->name('vehicles.consignment.cancel');
        Route::post('/estoque', [GarageVehicleController::class, 'store'])->name('vehicles.store');
        Route::get('/estoque/{vehicle}', [GarageVehicleController::class, 'show'])->name('vehicles.show');
        Route::post('/estoque/{vehicle}/encerrar-consignacao', [GarageVehicleController::class, 'endConsignment'])
            ->name('vehicles.consignment.end');
        Route::post('/estoque/{vehicle}/pedir-historico', [GarageVehicleController::class, 'requestHistoryAccess'])
            ->name('vehicles.consignment.request-history');
        Route::get('/estoque/{vehicle}/editar', [GarageVehicleController::class, 'edit'])->name('vehicles.edit');
        Route::put('/estoque/{vehicle}', [GarageVehicleController::class, 'update'])
            ->middleware('throttle:uploads')
            ->name('vehicles.update');
        Route::get('/estoque/{vehicle}/capas', [GarageVehicleController::class, 'editCovers'])->name('vehicles.covers');
        Route::put('/estoque/{vehicle}/capas', [GarageVehicleController::class, 'updateCovers'])
            ->middleware('throttle:uploads')
            ->name('vehicles.covers.update');
        Route::get('/manutencoes', [GarageMaintenanceController::class, 'index'])->name('maintenances.index');
        Route::get('/manutencoes/nova', [GarageMaintenanceController::class, 'create'])->name('maintenances.create');
        // Mesmo balde das demais rotas de upload: a OS do lojista também recebe nota fiscal.
        Route::post('/manutencoes', [GarageMaintenanceController::class, 'store'])
            ->middleware('throttle:uploads')
            ->name('maintenances.store');
        Route::get('/manutencoes/{maintenance}', [GarageMaintenanceController::class, 'show'])
            ->whereNumber('maintenance')
            ->name('maintenances.show');
    });

    Route::prefix('oficina')->middleware(['user.type:workshop', 'workshop.approved'])->name('workshop.')->group(function () {
        Route::get('/dashboard', [WorkshopDashboardController::class, 'index'])->name('dashboard');
        Route::get('/perfil', [WorkshopProfileController::class, 'show'])->name('profile.show');
        Route::get('/perfil/criar', [WorkshopProfileController::class, 'create'])->name('profile.create');
        // O cadastro e a edição da oficina recebem a logo (imagem), então também entram no balde.
        Route::post('/perfil', [WorkshopProfileController::class, 'store'])
            ->middleware('throttle:uploads')
            ->name('profile.store');
        Route::get('/perfil/editar', [WorkshopProfileController::class, 'edit'])->name('profile.edit');
        Route::put('/perfil', [WorkshopProfileController::class, 'update'])
            ->middleware('throttle:uploads')
            ->name('profile.update');
        Route::get('/manutencoes', [WorkshopMaintenanceController::class, 'index'])->name('maintenances.index');
        // A etapa 1 busca veículo por placa (?license_plate=) e por chassi (?chassis=): é consulta, e
        // leva o balde das buscas de conta logada, não o `search`, que é por IP
        // (App\Providers\AppServiceProvider).
        Route::get('/manutencoes/nova', [WorkshopMaintenanceController::class, 'create'])
            ->middleware('throttle:account-vehicle-search')
            ->name('maintenances.create');
        Route::post('/manutencoes', [WorkshopMaintenanceController::class, 'store'])
            ->middleware('throttle:uploads')
            ->name('maintenances.store');
        Route::get('/manutencoes/{maintenance}', [WorkshopMaintenanceController::class, 'show'])
            ->whereNumber('maintenance')
            ->name('maintenances.show');
        Route::post('/manutencoes/{maintenance}/convite/whatsapp', [WorkshopMaintenanceInviteController::class, 'whatsapp'])
            ->whereNumber('maintenance')
            ->middleware('throttle:30,1')
            ->name('maintenances.invite.whatsapp');
        Route::post('/manutencoes/{maintenance}/convite/email', [WorkshopMaintenanceInviteController::class, 'email'])
            ->whereNumber('maintenance')
            ->middleware('throttle:30,1')
            ->name('maintenances.invite.email');
        Route::get('/manutencoes/{maintenance}/editar', [WorkshopMaintenanceController::class, 'edit'])
            ->whereNumber('maintenance')
            ->name('maintenances.edit');
        Route::put('/manutencoes/{maintenance}', [WorkshopMaintenanceController::class, 'update'])
            ->whereNumber('maintenance')
            ->middleware('throttle:uploads')
            ->name('maintenances.update');
        Route::delete('/manutencoes/{maintenance}', [WorkshopMaintenanceController::class, 'destroy'])
            ->whereNumber('maintenance')
            ->name('maintenances.destroy');
        // Vistoria cautelar. A etapa 1 busca veículo por placa (?license_plate=) e por chassi
        // (?chassis=), igual à Nova OS: mesmo balde da conta logada, não o `search`, que é por IP.
        Route::get('/vistorias', [WorkshopInspectionController::class, 'index'])->name('inspections.index');
        Route::get('/vistorias/nova', [WorkshopInspectionController::class, 'create'])
            ->middleware('throttle:account-vehicle-search')
            ->name('inspections.create');
        // O laudo em PDF vem no formulário, então store e update entram no balde de upload.
        Route::post('/vistorias', [WorkshopInspectionController::class, 'store'])
            ->middleware('throttle:uploads')
            ->name('inspections.store');
        Route::get('/vistorias/{inspection}', [WorkshopInspectionController::class, 'show'])
            ->whereNumber('inspection')
            ->name('inspections.show');
        Route::get('/vistorias/{inspection}/editar', [WorkshopInspectionController::class, 'edit'])
            ->whereNumber('inspection')
            ->name('inspections.edit');
        Route::put('/vistorias/{inspection}', [WorkshopInspectionController::class, 'update'])
            ->whereNumber('inspection')
            ->middleware('throttle:uploads')
            ->name('inspections.update');
        Route::delete('/vistorias/{inspection}', [WorkshopInspectionController::class, 'destroy'])
            ->whereNumber('inspection')
            ->name('inspections.destroy');
        Route::get('/validacoes', [WorkshopReviewController::class, 'index'])->name('reviews.index');
        Route::post('/validacoes/{maintenance}/confirmar', [WorkshopReviewController::class, 'confirm'])
            ->whereNumber('maintenance')
            ->name('reviews.confirm');
        Route::post('/validacoes/{maintenance}/nao-reconheco', [WorkshopReviewController::class, 'reject'])
            ->whereNumber('maintenance')
            ->name('reviews.reject');
        Route::resource('mensagens', WorkshopMessageTemplateController::class)
            ->except(['show'])
            ->names('message-templates')
            ->parameters(['mensagens' => 'message_template']);
        Route::resource('garantias/templates', WorkshopWarrantyTemplateController::class)
            ->except(['show'])
            ->names('warranty-templates')
            ->parameters(['templates' => 'warranty_template']);
    });

    // Exceção consciente ao balde 'uploads': as rotas daqui que recebem arquivo (importar
    // prospecção, capa de post) ficam fora dele. Ver .ai/rules/routes.md.
    Route::prefix('admin')->middleware('admin')->name('admin.')->group(function () {
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('/usuarios', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('/usuarios/{user}', [AdminUserController::class, 'show'])->name('users.show');
        Route::put('/usuarios/{user}/fotos-manutencao', [AdminMaintenancePhotosFeatureController::class, 'user'])->name('users.maintenance-photos');
        // Quem emite laudo é escolha de um humano, oficina por oficina: ver
        // App\Features\VehicleInspections e .ai/rules/features.md.
        Route::put('/usuarios/{user}/vistoria-cautelar', [AdminVehicleInspectionsFeatureController::class, 'user'])->name('users.vehicle-inspections');
        Route::get('/veiculos', [AdminVehicleController::class, 'index'])->name('vehicles.index');
        Route::get('/veiculos/{vehicle}', [AdminVehicleController::class, 'show'])->name('vehicles.show');
        // Desfazer um vínculo de propriedade é ação da equipe, com motivo: ver
        // App\Services\Vehicle\VehicleOwnershipEndingService.
        Route::post('/veiculos/{vehicle}/proprietarios/{user}/encerrar', [AdminVehicleController::class, 'endOwnership'])
            ->whereNumber(['vehicle', 'user'])
            ->name('vehicles.end-ownership');
        Route::get('/manutencoes', [AdminMaintenanceController::class, 'index'])->name('maintenances.index');
        // Ocultar da consulta pública é ação da equipe, não do proprietário: ver
        // App\Services\Maintenance\MaintenancePublicVisibilityService.
        Route::post('/manutencoes/{maintenance}/ocultar', [AdminMaintenanceController::class, 'hide'])
            ->whereNumber('maintenance')
            ->name('maintenances.hide');
        Route::post('/manutencoes/{maintenance}/publicar', [AdminMaintenanceController::class, 'restore'])
            ->whereNumber('maintenance')
            ->name('maintenances.restore');
        Route::get('/vistorias', [AdminVehicleInspectionController::class, 'index'])->name('inspections.index');
        // Suprimir um laudo é ação da equipe, nunca do proprietário, que contesta: ver
        // App\Services\Inspection\InspectionPublicVisibilityService.
        Route::post('/vistorias/{inspection}/suprimir', [AdminVehicleInspectionController::class, 'hide'])
            ->whereNumber('inspection')
            ->name('inspections.hide');
        Route::post('/vistorias/{inspection}/publicar', [AdminVehicleInspectionController::class, 'restore'])
            ->whereNumber('inspection')
            ->name('inspections.restore');
        Route::get('/oficinas', [AdminWorkshopController::class, 'index'])->name('workshops.index');
        Route::put('/oficinas/{workshop}/fotos-manutencao', [AdminMaintenancePhotosFeatureController::class, 'workshop'])->name('workshops.maintenance-photos');
        Route::put('/oficinas/{workshop}/vistoria-cautelar', [AdminVehicleInspectionsFeatureController::class, 'workshop'])->name('workshops.vehicle-inspections');
        Route::post('/oficinas/{workshop}/aprovar', [AdminWorkshopController::class, 'approve'])->name('workshops.approve');
        Route::post('/oficinas/{workshop}/recusar', [AdminWorkshopController::class, 'reject'])->name('workshops.reject');
        Route::get('/prospeccao', [AdminOutreachController::class, 'index'])->name('outreach.index');
        Route::post('/prospeccao/importar', [AdminOutreachController::class, 'import'])->name('outreach.import');
        Route::post('/prospeccao/pausar', [AdminOutreachController::class, 'pause'])->name('outreach.pause');
        Route::post('/prospeccao/retomar', [AdminOutreachController::class, 'resume'])->name('outreach.resume');
        Route::post('/prospeccao/{prospect}/respondeu', [AdminOutreachController::class, 'markReplied'])->name('outreach.replied');
        Route::post('/prospeccao/{prospect}/convertida', [AdminOutreachController::class, 'markConverted'])->name('outreach.converted');
        Route::post('/prospeccao/{prospect}/devolvido', [AdminOutreachController::class, 'markBounced'])->name('outreach.bounced');
        Route::post('/prospeccao/{prospect}/descadastrar', [AdminOutreachController::class, 'unsubscribe'])->name('outreach.unsubscribe');
        Route::get('/lojas', [AdminGarageController::class, 'index'])->name('garages.index');
        Route::put('/lojas/{garage}/fotos-manutencao', [AdminMaintenancePhotosFeatureController::class, 'garage'])->name('garages.maintenance-photos');
        Route::post('/lojas/{garage}/aprovar', [AdminGarageController::class, 'approve'])->name('garages.approve');
        Route::post('/lojas/{garage}/recusar', [AdminGarageController::class, 'reject'])->name('garages.reject');
        Route::get('/consignacoes', [AdminConsignmentController::class, 'index'])->name('consignments.index');
        Route::get('/consignacoes/{consignment}/procuracao', [AdminConsignmentController::class, 'downloadPowerOfAttorney'])
            ->name('consignments.power-of-attorney');
        Route::post('/consignacoes/{consignment}/aprovar', [AdminConsignmentController::class, 'approve'])->name('consignments.approve');
        Route::post('/consignacoes/{consignment}/recusar', [AdminConsignmentController::class, 'reject'])->name('consignments.reject');
        Route::post('/consignacoes/{consignment}/revogar', [AdminConsignmentController::class, 'revoke'])->name('consignments.revoke');
        Route::post('/consignacoes/{consignment}/arquivar-contestacao', [AdminConsignmentController::class, 'clearDispute'])
            ->name('consignments.clear-dispute');
        Route::get('/mapa/oficinas', [AdminMapController::class, 'workshops'])->name('maps.workshops');
        Route::get('/mapa/usuarios', [AdminMapController::class, 'users'])->name('maps.users');
        Route::get('/marcas', [AdminVehicleBrandController::class, 'index'])->name('brands.index');
        Route::get('/marcas/nova', [AdminVehicleBrandController::class, 'create'])->name('brands.create');
        Route::post('/marcas', [AdminVehicleBrandController::class, 'store'])->name('brands.store');
        Route::get('/marcas/{brand}', [AdminVehicleBrandController::class, 'show'])->name('brands.show');
        Route::get('/marcas/{brand}/editar', [AdminVehicleBrandController::class, 'edit'])->name('brands.edit');
        Route::put('/marcas/{brand}', [AdminVehicleBrandController::class, 'update'])->name('brands.update');
        Route::delete('/marcas/{brand}', [AdminVehicleBrandController::class, 'destroy'])->name('brands.destroy');
        Route::get('/blog', [AdminBlogPostController::class, 'index'])->name('blog.index');
        Route::get('/blog/novo', [AdminBlogPostController::class, 'create'])->name('blog.create');
        Route::post('/blog', [AdminBlogPostController::class, 'store'])->name('blog.store');
        Route::post('/blog/pre-visualizacao', [AdminBlogPostController::class, 'preview'])->name('blog.preview');
        Route::get('/blog/comentarios', [AdminBlogCommentController::class, 'index'])->name('blog.comments.index');
        Route::post('/blog/comentarios/{comment}/aprovar', [AdminBlogCommentController::class, 'approve'])->name('blog.comments.approve');
        Route::post('/blog/comentarios/{comment}/ocultar', [AdminBlogCommentController::class, 'hide'])->name('blog.comments.hide');
        Route::delete('/blog/comentarios/{comment}', [AdminBlogCommentController::class, 'destroy'])->name('blog.comments.destroy');
        Route::get('/blog/categorias', [AdminBlogCategoryController::class, 'index'])->name('blog.categories.index');
        Route::post('/blog/categorias', [AdminBlogCategoryController::class, 'store'])->name('blog.categories.store');
        Route::put('/blog/categorias/{category}', [AdminBlogCategoryController::class, 'update'])->name('blog.categories.update');
        Route::delete('/blog/categorias/{category}', [AdminBlogCategoryController::class, 'destroy'])->name('blog.categories.destroy');
        Route::get('/blog/{post}/editar', [AdminBlogPostController::class, 'edit'])->name('blog.edit');
        Route::put('/blog/{post}', [AdminBlogPostController::class, 'update'])->name('blog.update');
        Route::delete('/blog/{post}', [AdminBlogPostController::class, 'destroy'])->name('blog.destroy');
        Route::post('/marcas/{brand}/modelos', [AdminVehicleModelController::class, 'store'])->name('brands.models.store');
        Route::put('/modelos/{model}', [AdminVehicleModelController::class, 'update'])->name('models.update');
        Route::delete('/modelos/{model}', [AdminVehicleModelController::class, 'destroy'])->name('models.destroy');
    });
});
