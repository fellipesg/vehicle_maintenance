# Project Rules Index

Before planning or editing, find the row whose globs match the file's path and read that rule file.

Paths starting with `frontend/` are **not in this repository**. They belong to the Flutter app
([vehicle_maintenance_frontend](https://github.com/fellipesg/vehicle_maintenance_frontend)), which some
setups check out as a sibling `frontend/` directory. Those rules are kept here because the two clients
must agree on the same contract; they are listed in a separate table below.

## This repository (Laravel)

| Applies to | Rule file |
| --- | --- |
| app/Providers/AppServiceProvider.php,app/Support/Account/PasswordGuessLimit.php,app/Rules/MatchesIdentityPassword.php,app/Http/Requests/Web/StoreContactRequest.php,config/services.php | .ai/rules/abuse-guards.md |
| resources/views/admin/maintenances/**,resources/views/admin/vehicles/show.blade.php | .ai/rules/admin-vehicles.md |
| app/Http/Controllers/Web/Admin/**,resources/views/components/admin/visibility-trail.blade.php | .ai/rules/admin.md |
| app/Features/**,app/Support/Maintenance/MaintenancePhotoAccess.php,app/Support/Inspection/InspectionAccess.php,app/Http/Controllers/Web/Admin/MaintenancePhotosFeatureController.php,app/Http/Controllers/Web/Admin/VehicleInspectionsFeatureController.php,app/Http/Requests/Web/Admin/**,resources/views/components/admin/maintenance-photos-toggle.blade.php,resources/views/components/admin/vehicle-inspections-toggle.blade.php,config/pennant.php,app/Http/Controllers/Web/Workshop/DashboardController.php,app/Support/Maintenance/WorkshopMaintenanceFilters.php | .ai/rules/features.md |
| config/outreach.php,app/Mail/WorkshopProspectInviteMail.php,app/Jobs/SendWorkshopProspectInvite.php,app/Services/Outreach/**,app/Console/Commands/*Prospect*,app/Console/Commands/ExtractReceitaProspects.php,app/Http/Controllers/Web/OutreachController.php,app/Http/Controllers/Web/Admin/OutreachController.php,app/Models/WorkshopProspect.php,app/Models/EmailSuppression.php,resources/views/emails/outreach/**,resources/views/outreach/**,resources/views/admin/outreach/** | .ai/rules/outreach.md |
| app/Http/Controllers/Api/**, app/Http/Controllers/Api/VehicleController.php, app/Support/Maintenance/MaintenancePhotoUrls.php, app/Http/Resources/Api/V1/MaintenancePhotoResource.php, app/Http/Resources/Api/V1/MaintenanceResource.php, app/Http/Resources/Api/V1/UserResource.php, app/Http/Resources/Api/V1/WorkshopResource.php, app/Support/Workshop/WorkshopStatusVisibility.php | .ai/rules/api.md |
| app/Http/Requests/Api/** | .ai/rules/requests-api.md |
| app/Http/Controllers/Web/BlogController.php,app/Http/Controllers/Web/Admin/BlogPostController.php,app/Models/BlogPost.php,app/Support/BlogCoverArt.php,app/Models/BlogComment.php,app/Http/Controllers/Web/BlogCommentController.php,app/Http/Controllers/Web/Admin/BlogCommentController.php,resources/views/blog/**,resources/views/admin/blog/**,resources/views/components/blog/** | .ai/rules/blog.md |
| .github/workflows/**,Makefile,Dockerfile,phpunit.xml,phpunit.pgsql.xml | .ai/rules/ci.md |
| resources/views/components/vehicle-cover.blade.php | .ai/rules/components.md |
| config/legal.php,config/mail.php,config/cors.php | .ai/rules/config.md |
| app/Models/VehicleConsignment.php,app/Services/Vehicle/VehicleConsignmentService.php,app/Http/Controllers/Web/Concerns/HandlesVehicleConsignment.php,app/Http/Controllers/Web/ConsignmentOwnerController.php,app/Http/Controllers/Web/Admin/ConsignmentController.php,resources/views/vehicles/entry/**,resources/views/garage/vehicles/_consignment-status.blade.php | .ai/rules/consignment.md |
| resources/css/**,resources/views/**,resources/js/** | .ai/rules/design-tokens.md |
| resources/views/components/{vehicle,maintenance,inspection}/**,resources/views/maintenances/**,resources/views/components/provenance-*.blade.php | .ai/rules/domain-components.md |
| resources/views/garage/**,app/Http/Controllers/Web/Garage/**,app/Support/Vehicle/DealerStock.php,app/Http/Middleware/EnsureGarageApproved.php,app/Http/Middleware/EnsureWorkshopApproved.php,app/Services/Garage/**,app/Services/Workshop/WorkshopReview.php,app/Enums/WorkshopStatus.php,app/Models/Workshop.php,app/Http/Controllers/Web/User/WorkshopDirectoryController.php,app/Http/Controllers/Web/Admin/WorkshopController.php | .ai/rules/garage.md |
| app/Models/Identity.php,app/Http/Controllers/Web/SignupController.php,app/Http/Requests/Web/Signup/**,app/Http/Requests/Concerns/ValidatesWorkshopProfile.php,app/Http/Middleware/EnsureSignupStep.php,app/Support/Account/SignupFlow.php,app/Services/User/OwnerSignupService.php,app/Services/Workshop/WorkshopSignupService.php,resources/views/auth/signup/**,app/Models/User.php,app/Http/Controllers/Web/AuthController.php,app/Http/Controllers/Web/Auth/PasswordResetController.php,app/Http/Controllers/Api/PasswordController.php,app/Http/Controllers/Api/TwoFactorController.php,app/Services/TwoFactorService.php,app/Services/User/DeleteUserAccount.php,app/Rules/AvailableForUserType.php,app/Rules/MatchesIdentityPassword.php,config/auth.php,database/factories/UserFactory.php,database/factories/IdentityFactory.php | .ai/rules/identity.md |
| app/Services/Invoice/**,app/Http/Controllers/Web/Concerns/StoresMaintenanceInvoices.php,app/Http/Controllers/Api/InvoiceController.php,app/Rules/InvoiceFile.php | .ai/rules/invoices.md |
| app/Support/Vehicle/IssuerIndependence.php,app/Exceptions/SelfAttestationException.php,app/Services/Maintenance/MaintenanceVerificationStamper.php,app/Services/Maintenance/WorkshopReviewService.php,app/Services/Inspection/VehicleInspectionService.php,app/Policies/MaintenancePolicy.php,app/Policies/VehicleInspectionPolicy.php,app/Support/Inspection/InspectionAccess.php,app/Http/Controllers/Web/Workshop/ReviewController.php | .ai/rules/issuer-independence.md |
| app/Models/VehicleInspection.php,app/Models/InspectionVisibilityEvent.php,app/Enums/VisibilityEventAction.php,app/Services/Inspection/**,app/Support/Inspection/**,app/Enums/Inspection*,app/Enums/SuppressionCategory.php,app/Policies/VehicleInspectionPolicy.php,app/Features/VehicleInspections.php,app/Support/Maintenance/VerificationCode.php,app/Http/Controllers/Web/Workshop/InspectionController.php,app/Http/Controllers/Web/InspectionReportController.php,app/Http/Controllers/Web/PublicInspectionController.php,app/Http/Requests/Web/Workshop/*VehicleInspectionRequest.php,app/Http/Requests/Concerns/ValidatesVehicleInspection.php,resources/views/workshop/inspections/**,resources/views/public/inspection.blade.php,resources/views/components/inspection/**,app/Services/Vehicle/VehicleMaintenancePdfExporter.php,app/Http/Controllers/Web/User/InspectionDisputeController.php,app/Http/Controllers/Web/Admin/VehicleInspectionController.php,resources/views/admin/inspections/** | .ai/rules/inspections.md |
| app/Jobs/**,app/Console/Commands/PurgePendingMaintenanceAttachments.php | .ai/rules/jobs.md |
| resources/js/user-portal.js,resources/js/owner-maintenance-form.js,resources/js/maintenance-kilometer-range.js,resources/js/utils/maintenance-kilometers.js | .ai/rules/js.md |
| resources/views/components/landing/**,resources/views/home.blade.php | .ai/rules/landing-views.md |
| resources/views/layouts/** | .ai/rules/layouts.md |
| resources/views/legal/**,app/Support/LegalDocument.php,app/Http/Controllers/Web/LegalController.php | .ai/rules/legal.md |
| app/Listeners/** | .ai/rules/listeners.md |
| lang/**,app/Http/**,config/app.php,phpunit.xml,phpunit.pgsql.xml | .ai/rules/locale.md |
| app/Mail/** | .ai/rules/mail.md |
| config/queue.php,config/cache.php,config/session.php,app/Jobs/**,docker-compose.yml | .ai/rules/messaging.md |
| app/Models/Vehicle.php,app/Support/VehiclePlateSearch.php,database/migrations/*vehicle_plates* | .ai/rules/migrations.md |
| app/Observers/**,app/Models/VehicleOdometerReading.php,app/Services/Vehicle/VehicleOdometerLog.php,app/Console/Commands/BackfillOdometerReadingsCommand.php | .ai/rules/models.md |
| app/Services/Maintenance/MaintenanceVerificationStamper.php,app/Models/Maintenance.php,app/Models/MaintenanceVisibilityEvent.php,app/Enums/SuppressionCategory.php,app/Models/MaintenancePhoto.php,app/Services/Maintenance/**,app/Support/Maintenance/MaintenanceRedactor.php,app/Services/Vehicle/VehicleMileageService.php,app/Services/Maintenance/MaintenancePublicVisibilityService.php,app/Support/UploadedImageExtension.php,app/Services/Workshop/WorkshopLogoService.php,app/Services/Blog/BlogCoverService.php,app/Console/Commands/FixImageExtensionsCommand.php | .ai/rules/models.md |
| app/Notifications/** | .ai/rules/notifications.md |
| app/Services/Workshop/WorkshopMessageTemplateDispatcher.php,app/Enums/WorkshopMessageTrigger.php,app/Enums/WorkshopPlan.php,app/Support/Workshop/WorkshopPlanLimits.php,app/Support/WorkshopMessageTemplateRenderer.php,config/workshop_messages.php,app/Http/Requests/Web/Workshop/*MessageTemplateRequest.php,app/Http/Requests/Api/V1/*WorkshopMessageTemplateRequest.php,app/Support/Workshop/WorkshopMessageConsent.php,app/Models/WorkshopMessageOptOut.php,app/Http/Controllers/Web/WorkshopMessageOptOutController.php,app/Notifications/WorkshopFollowUpNotification.php,resources/views/workshop/message-templates/**,app/Rules/KnownMessageTemplateTags.php | .ai/rules/workshop-messages.md |
| resources/views/pdfs/vehicle_maintenance_export.blade.php,app/Services/Vehicle/VehiclePdfMaintenancePhotos.php,app/Services/Vehicle/VehicleMaintenancePdfExporter.php,app/Services/Vehicle/VehiclePdfExportService.php,app/Http/Controllers/Api/VehiclePdfExportController.php,app/Http/Controllers/Web/User/VehiclePdfExportDownloadController.php,app/Console/Commands/CleanupVehiclePdfExports.php | .ai/rules/pdfs.md |
| app/Policies/** | .ai/rules/policies.md |
| routes/*.php | .ai/rules/routes.md |
| app/Support/Seo/**,app/Http/Middleware/NoIndex.php,app/Http/Controllers/Web/LlmsTxtController.php,app/Http/Controllers/Web/SitemapController.php,config/seo.php,resources/views/layouts/partials/seo-head.blade.php,resources/views/components/seo/**,public/robots.txt | .ai/rules/seo.md |
| config/security.php,app/Http/Middleware/SetSecurityHeaders.php,app/Support/Security/**,app/Http/Controllers/Web/CspReportController.php,resources/views/layouts/**,resources/views/components/{analytics,adsense,notification-bell,terms-scroll-accept}.blade.php | .ai/rules/security-headers.md |
| bootstrap/app.php,app/Support/PortalAccess.php,app/Support/FriendlyHttpErrors.php,app/Http/Controllers/Web/Auth/**,app/Http/Controllers/Web/AuthController.php | .ai/rules/portal-access.md |
| resources/views/layouts/**,app/Enums/Portal.php | .ai/rules/portal-shell.md |
| app/Support/Suppression/**,resources/views/components/vehicle/removed-records.blade.php | .ai/rules/public-lookup.md |
| app/Http/Controllers/Web/Public*,resources/views/public/**,app/Http/Resources/Api/V1/**,app/Support/Vehicle/VehicleIdentifierVisibility.php,app/Support/Vehicle/VehicleIdentifierMask.php,app/Support/Workshop/WorkshopVehicleVisibility.php,app/Support/Workshop/WorkshopVehicleStep.php,app/Http/Controllers/Web/Concerns/ResolvesWorkshopVehicle.php,app/Http/Controllers/Web/Workshop/MaintenanceController.php,app/Http/Controllers/Web/Workshop/InspectionController.php,resources/views/workshop/maintenances/**,resources/views/workshop/inspections/**,resources/views/workshop/_vehicle-step.blade.php,resources/views/workshop/_vehicle-identifier.blade.php | .ai/rules/public-lookup.md |
| scripts/crop-brand-assets.php | .ai/rules/scripts.md |
| app/Support/DemoWorkshopLogoGenerator.php | .ai/rules/support.md |
| resources/css/provenance.css | .ai/rules/theme.md |
| resources/views/components/ui/**,resources/views/** | .ai/rules/ui-components.md |
| resources/js/** | .ai/rules/ui-scripts.md |
| resources/views/user/vehicles/** | .ai/rules/user-vehicles.md |
| app/Services/User/**,app/Models/User.php,app/Http/Requests/Web/Account/UpdateAccountPreferencesRequest.php | .ai/rules/user.md |
| resources/views/{user,garage,public}/**/*.blade.php | .ai/rules/usergaragepublic.md |
| app/Services/Vehicle/VehicleMaintenancePdfExporter.php, app/Services/Vehicle/VehicleCoverService.php, app/Services/Vehicle/VehiclePdfMaintenancePhotos.php | .ai/rules/vehicle.md |
| resources/views/vehicles/entry/**,app/Http/Controllers/Web/Concerns/*Vehicle*,app/Support/Vehicle/VehicleEntryFlow.php,app/Services/Vehicle/VehicleOwnershipService.php,app/Services/Crlv/** | .ai/rules/vehicles-entry.md |
| resources/views/vendor/mail/** | .ai/rules/vendor-mail.md |
| resources/views/layouts/**,resources/views/admin/** | .ai/rules/views-admin.md |
| resources/views/**, resources/views/home.blade.php | .ai/rules/views.md |
| app/Http/Controllers/{Web,Api}/AuthController.php | .ai/rules/web-api.md |

## Sibling Flutter repo (`frontend/`, not checked out here)

Read these only when working on the mobile app, or when a change here alters a contract the app mirrors
(provenance tokens and wording, vehicle covers, `/my-vehicles` caching).

| Applies to (Flutter repo) | Rule file |
| --- | --- |
| frontend/lib/models/maintenance_item.dart | .ai/rules/lib-models.md |
| frontend/lib/widgets/provenance/** | .ai/rules/provenance.md |
| frontend/lib/repositories/vehicle_repository.dart | .ai/rules/repositories.md |
| frontend/lib/views/vehicles/** | .ai/rules/vehicles.md |
| frontend/lib/theme/provenance.dart | .ai/rules/theme.md (shared with `resources/css/provenance.css`) |
