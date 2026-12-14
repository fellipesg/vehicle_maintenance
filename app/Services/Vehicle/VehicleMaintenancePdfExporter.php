<?php

namespace App\Services\Vehicle;

use App\Models\Invoice;
use App\Models\MaintenancePhoto;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Support\AppStorage;
use App\Support\Inspection\InspectionRedactor;
use App\Support\Maintenance\MaintenancePhotoAccess;
use App\Support\Maintenance\MaintenanceRedactor;
use App\Support\Suppression\HistoryGap;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use setasign\Fpdi\Fpdi;
use Symfony\Component\HttpFoundation\Response;

class VehicleMaintenancePdfExporter
{
    public const COVER_CROP_WIDTH = 760;

    public const COVER_CROP_HEIGHT = 228;

    public const WORKSHOP_LOGO_CROP_WIDTH = 120;

    public const WORKSHOP_LOGO_CROP_HEIGHT = 130;

    public const WORKSHOP_LOGO_DISPLAY_WIDTH = 120;

    public const WORKSHOP_LOGO_DISPLAY_HEIGHT = 130;

    public const WORKSHOP_LOGO_EMBED_SCALE = 2;

    public const LETTERHEAD_JPEG_QUALITY = 92;

    /** Margem da página no Dompdf (1,2 cm, em pontos): o rodapé de página fica dentro dela. */
    private const PAGE_MARGIN_PT = 34.0;

    /** Rodapé de página em #5a7289 (automotive-500), o mesmo cinza dos rótulos do PDF. */
    private const PAGE_FOOTER_COLOR = [90 / 255, 114 / 255, 137 / 255];

    private const PAGE_FOOTER_FONT_SIZE = 7.5;

    public function __construct(
        private readonly VehiclePdfMaintenancePhotos $maintenancePhotos,
    ) {}

    /**
     * $viewer: quem pediu o PDF, para o MaintenanceRedactor (null = qualquer pessoa de fora).
     * $maskIdentifiers: quem pediu o PDF não é o dono atual (VehiclePolicy::update), como o lojista em
     * consignação ou o admin. O PDF sai com chassi e RENAVAM parciais (VehicleIdentifierMask) e sem
     * o código do motor, a mesma regra da API e da ficha na web. Quem decide é quem enfileira o PDF
     * (App\Jobs\GenerateVehicleMaintenancePdfExport, App\Jobs\EmailVehicleMaintenancePdf), que
     * sabe quem pediu. As fotos das OS dependem da preferência do dono atual e de quem pediu
     * (VehiclePdfMaintenancePhotos).
     *
     * @return array{
     *     content: string,
     *     filename: string,
     *     invoices: list<array{filename: string, content: string, mime: string}>,
     *     temps: list<string>
     * }
     */
    public function generate(Vehicle $vehicle, bool $maskIdentifiers = false, ?User $viewer = null): array
    {
        // Fotos das OS só quando quem pediu o PDF tem as fotos das manutenções ligadas na conta
        // (MaintenancePhotoAccess) e o proprietário atual autorizou (VehiclePdfMaintenancePhotos).
        $photoOwner = MaintenancePhotoAccess::allows($viewer)
            ? $this->maintenancePhotos->ownerAllowingPhotos($vehicle)
            : null;

        $relations = [
            'plates' => fn ($q) => $q->orderByDesc('started_at')->orderByDesc('created_at'),
            'maintenances.items.warranty',
            'maintenances.generalWarranty',
            'maintenances.invoices',
            'maintenances.checklists',
            'maintenances.user',
            'maintenances.workshop',
            'maintenances.verifiedWorkshop',
        ];

        if ($photoOwner !== null) {
            $relations['maintenances.photos'] = fn ($query) => $query
                ->where('subject', MaintenancePhoto::SUBJECT_VEHICLE)
                ->whereIn('stage', [MaintenancePhoto::STAGE_BEFORE, MaintenancePhoto::STAGE_AFTER])
                ->orderBy('sort')
                ->orderBy('id');
        }

        $vehicle->load($relations);

        $vehicle->setRelation(
            'maintenances',
            // O PDF circula fora do RevisaLog: OS de oficina sem proprietário sai na forma mínima, sem
            // notas nem fotos, e as ocultadas pelo proprietário não entram (MaintenanceRedactor). Quem
            // pediu o PDF é o viewer: o proprietário que ocultou um registro ainda o vê no próprio PDF.
            MaintenanceRedactor::redactAll($vehicle->maintenances, $viewer)->sortByDesc('maintenance_date')->values()
        );

        $inspections = $this->inspectionsForPdf($vehicle, $viewer);

        $temps = [];

        try {
            // O dono atual vê o antes/depois; qualquer outra pessoa que exporta, só as fotos públicas.
            $photoSelection = $photoOwner !== null
                ? $this->maintenancePhotos->select($vehicle->maintenances, $viewer !== null && $viewer->is($photoOwner))
                : [];

            $pathsToFetch = array_values(array_unique([
                ...$this->collectAssetPaths($vehicle),
                ...$this->inspectionLogoPaths($inspections),
                ...$this->maintenancePhotos->paths($photoSelection),
            ]));
            $copies = AppStorage::localCopies($pathsToFetch);

            $workshopLogos = [];
            foreach ($vehicle->maintenances as $maintenance) {
                if ($maintenance->workshop_id === null) {
                    continue;
                }

                $logoPath = $maintenance->verifiedWorkshop?->logo_path
                    ?? $maintenance->workshop?->logo_path;
                if (! is_string($logoPath) || $logoPath === '') {
                    continue;
                }

                $workshopLogos[$maintenance->id] = $this->workshopLogoSrcFromCopy(
                    $copies[$logoPath] ?? null,
                    $temps,
                );
            }

            $inspectionWorkshopLogos = [];
            foreach ($inspections as $inspection) {
                $logoPath = $inspection->workshop?->logo_path;
                if (! is_string($logoPath) || $logoPath === '') {
                    continue;
                }

                $inspectionWorkshopLogos[$inspection->id] = $this->workshopLogoSrcFromCopy(
                    $copies[$logoPath] ?? null,
                    $temps,
                );
            }

            $coverPath = $vehicle->coverPathForPdf();
            $coverImageSrc = is_string($coverPath) && $coverPath !== ''
                ? $this->coverImageSrcFromCopy($copies[$coverPath] ?? null, $temps)
                : null;

            $maintenancePhotos = $this->maintenancePhotos->embed($photoSelection, $copies, $temps);

            $pdf = Pdf::loadView('pdfs.vehicle_maintenance_export', [
                'vehicle' => $vehicle,
                'inspections' => $inspections,
                'inspectionWorkshopLogos' => $inspectionWorkshopLogos,
                'maintenancePhotos' => $maintenancePhotos,
                'identifiersMasked' => $maskIdentifiers,
                // A lápide da supressão é do chassi, não do leitor: a conta não passa pelos
                // redatores acima, que tiram justamente o registro suprimido.
                'removedRecords' => HistoryGap::forVehicle($vehicle),
                'coverImageSrc' => $coverImageSrc,
                'workshopLogos' => $workshopLogos,
                'workshopLogoWidth' => self::WORKSHOP_LOGO_DISPLAY_WIDTH,
                'workshopLogoHeight' => self::WORKSHOP_LOGO_DISPLAY_HEIGHT,
                'revisalogCoverLogoSrc' => $this->revisalogBrandPath('lockup-horizontal-tagline.png'),
                'revisalogLogoSrc' => $this->revisalogLetterheadLogoSrc(),
            ]);
            $pdf->setPaper('a4', 'portrait');
            $pdf->render();
            $this->stampPageFooter($pdf->getDomPDF(), $vehicle);

            $mainPdfContent = $pdf->output();
            $invoiceCopies = $this->invoiceCopiesFromPrefetched($vehicle, $copies, $temps);
            $invoicePdfs = array_values(array_filter(
                $invoiceCopies,
                fn (array $copy): bool => $this->isPdfInvoice($copy['invoice']),
            ));
            $content = $invoicePdfs === []
                ? $mainPdfContent
                : $this->mergePdfs($mainPdfContent, array_column($invoicePdfs, 'path'));
            $invoices = $this->invoiceAttachments($vehicle, $invoiceCopies);
        } catch (\Throwable $e) {
            $this->cleanupTemps($temps);

            throw $e;
        }

        return [
            'content' => $content,
            'filename' => $this->downloadFilename($vehicle),
            'invoices' => $invoices,
            'temps' => $temps,
        ];
    }

    /**
     * Rodapé de toda página do histórico: o veículo à esquerda (folha solta continua identificada) e
     * "RevisaLog · Página X de Y" à direita, na margem inferior. Desenhado no canvas depois do
     * render, fora do HTML, então não mexe no layout das tabelas (.ai/rules/pdfs.md). As notas
     * fiscais em PDF anexadas depois pelo merge ficam sem esse rodapé: são documentos próprios.
     */
    private function stampPageFooter(Dompdf $dompdf, Vehicle $vehicle): void
    {
        $fontMetrics = $dompdf->getFontMetrics();
        $font = $fontMetrics->getFont('DejaVu Sans', 'normal');

        if ($font === null) {
            return;
        }

        $vehicleLabel = collect([trim("{$vehicle->brand} {$vehicle->model}"), (string) $vehicle->license_plate])
            ->filter(fn (string $part): bool => $part !== '')
            ->implode(' · ');

        $dompdf->getCanvas()->page_script(function (int $pageNumber, int $pageCount, CPDF $canvas, FontMetrics $metrics) use ($font, $vehicleLabel): void {
            $size = self::PAGE_FOOTER_FONT_SIZE;
            $y = $canvas->get_height() - 24;
            $pageLabel = "RevisaLog · Página {$pageNumber} de {$pageCount}";
            $pageLabelX = $canvas->get_width() - self::PAGE_MARGIN_PT - $metrics->getTextWidth($pageLabel, $font, $size);

            if ($vehicleLabel !== '') {
                $canvas->text(self::PAGE_MARGIN_PT, $y, $vehicleLabel, $font, $size, self::PAGE_FOOTER_COLOR);
            }

            $canvas->text($pageLabelX, $y, $pageLabel, $font, $size, self::PAGE_FOOTER_COLOR);
        });
    }

    public function download(Vehicle $vehicle, bool $maskIdentifiers = false, ?User $viewer = null): Response
    {
        $file = $this->generate($vehicle, $maskIdentifiers, $viewer);

        try {
            return response($file['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $this->attachmentDisposition($file['filename']),
            ]);
        } finally {
            $this->cleanupTemps($file['temps']);
        }
    }

    public function downloadFilename(Vehicle $vehicle): string
    {
        $base = sprintf(
            'historico_manutencoes_%s_%s_%s',
            $vehicle->license_plate ?? 'sem-placa',
            $vehicle->brand,
            now()->format('Y-m-d'),
        );

        $ascii = Str::of($base)
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '_')
            ->trim('_')
            ->value();

        if ($ascii === '') {
            $ascii = 'historico_manutencoes_'.now()->format('Y-m-d');
        }

        return $ascii.'.pdf';
    }

    public function attachmentDisposition(string $filename): string
    {
        $safe = str_ends_with(strtolower($filename), '.pdf') ? $filename : $filename.'.pdf';

        return 'attachment; filename="'.$safe.'"; filename*=UTF-8\'\''.rawurlencode($safe);
    }

    /**
     * @param  list<string>  $temps
     */
    public function cleanupTemps(array $temps): void
    {
        foreach ($temps as $temp) {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    /**
     * @return list<string>
     */
    /**
     * Vistorias cautelares que este PDF pode mostrar, da mais recente à mais antiga.
     *
     * Passa pela consulta limitada (Vehicle::inspectionsVisibleTo) e não pela relação crua, porque o
     * PDF é o histórico inteiro e circula fora do RevisaLog: o laudo de um carro cujo histórico o
     * leitor não tem — a consignação sem liberação — não pode entrar por aqui. Depois pelo
     * InspectionRedactor, que rejeita o laudo suprimido pela equipe e, de quem só vê a forma mínima,
     * tira a prosa (resumo, observações de cada eixo e o PDF do laudo), mantendo veredito, data,
     * hodômetro, validade, emissor, código e o status de cada eixo (.ai/rules/inspections.md).
     *
     * Sem viewer (o comando de demonstração) vale a forma mínima e só o que não foi suprimido.
     *
     * @return Collection<int, VehicleInspection>
     */
    private function inspectionsForPdf(Vehicle $vehicle, ?User $viewer): Collection
    {
        $query = $viewer !== null
            ? $vehicle->inspectionsVisibleTo($viewer)
            : $vehicle->inspections()->publiclyVisible();

        return InspectionRedactor::redactAll($query->with('workshop')->get(), $viewer);
    }

    /**
     * @param  Collection<int, VehicleInspection>  $inspections
     * @return list<string>
     */
    private function inspectionLogoPaths(Collection $inspections): array
    {
        $paths = [];

        foreach ($inspections as $inspection) {
            $logoPath = $inspection->workshop?->logo_path;
            if (is_string($logoPath) && $logoPath !== '') {
                $paths[] = $logoPath;
            }
        }

        return array_values(array_unique($paths));
    }

    private function collectAssetPaths(Vehicle $vehicle): array
    {
        $paths = [];

        if (is_string($vehicle->cover_photo_path) && $vehicle->cover_photo_path !== '') {
            $paths[] = $vehicle->cover_photo_path;
        }

        if (is_string($vehicle->cover_photo_portrait_path) && $vehicle->cover_photo_portrait_path !== '') {
            $paths[] = $vehicle->cover_photo_portrait_path;
        }

        foreach ($vehicle->maintenances as $maintenance) {
            $logoPath = $maintenance->workshop?->logo_path;
            if (is_string($logoPath) && $logoPath !== '') {
                $paths[] = $logoPath;
            }

            foreach ($maintenance->invoices ?? [] as $invoice) {
                $filePath = (string) $invoice->file_path;
                if ($filePath !== '') {
                    $paths[] = $filePath;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    private function revisalogBrandPath(string $filename): ?string
    {
        $path = public_path('images/brand/'.$filename);

        return is_file($path) ? $path : null;
    }

    private function revisalogLetterheadLogoSrc(): ?string
    {
        $path = public_path('images/brand/lockup-stacked-bar.png');
        if (! is_file($path)) {
            return $this->revisalogBrandPath('lockup-stacked-bar.png');
        }

        $bytes = file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $cropped = $this->brandBytesCroppedToLetterheadFrame($bytes);

        return $cropped !== null
            ? 'data:image/jpeg;base64,'.base64_encode($cropped)
            : $this->revisalogBrandPath('lockup-stacked-bar.png');
    }

    private function brandBytesCroppedToLetterheadFrame(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);

        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            imagedestroy($source);

            return null;
        }

        $outputWidth = self::WORKSHOP_LOGO_DISPLAY_WIDTH * self::WORKSHOP_LOGO_EMBED_SCALE;
        $outputHeight = self::WORKSHOP_LOGO_DISPLAY_HEIGHT * self::WORKSHOP_LOGO_EMBED_SCALE;
        $targetRatio = $outputWidth / $outputHeight;

        $windowY = (int) round($sourceHeight * 0.02);
        $windowHeight = (int) round($sourceHeight * 0.58);
        $cropX = 0;
        $cropWidth = $sourceWidth;
        $cropHeight = $windowHeight;
        $cropY = $windowY;

        $windowRatio = $cropWidth / $cropHeight;

        if ($windowRatio > $targetRatio) {
            $cropWidth = (int) round($cropHeight * $targetRatio);
            $cropX = (int) round(($sourceWidth - $cropWidth) / 2);
        } else {
            $cropHeight = (int) round($cropWidth / $targetRatio);
        }

        if ($cropY + $cropHeight > $sourceHeight) {
            $cropHeight = $sourceHeight - $cropY;
        }

        $frame = imagecreatetruecolor($outputWidth, $outputHeight);

        if ($frame === false) {
            imagedestroy($source);

            return null;
        }

        try {
            imagecopyresampled(
                $frame,
                $source,
                0,
                0,
                $cropX,
                $cropY,
                $outputWidth,
                $outputHeight,
                $cropWidth,
                $cropHeight,
            );

            ob_start();
            imagejpeg($frame, null, self::LETTERHEAD_JPEG_QUALITY);
            $jpeg = ob_get_clean();

            return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
        } finally {
            imagedestroy($source);
            imagedestroy($frame);
        }
    }

    /**
     * @param  array{path: string, temporary: bool, content?: string}|null  $copy
     * @param  list<string>  $temps
     */
    private function imageSrcFromCopy(?array $copy, array &$temps): ?string
    {
        if ($copy === null) {
            return null;
        }

        if ($copy['temporary']) {
            $temps[] = $copy['path'];
        }

        $bytes = $copy['content'] ?? (is_file($copy['path']) ? file_get_contents($copy['path']) : false);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg';
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/gif'], true)) {
            $converted = $this->coverBytesAsJpeg($bytes);
            if ($converted === null) {
                return null;
            }

            $bytes = $converted;
            $mime = 'image/jpeg';
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    private function coverBytesAsJpeg(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        try {
            ob_start();
            imagejpeg($image, null, 85);
            $jpeg = ob_get_clean();

            return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * @param  array{path: string, temporary: bool, content?: string}|null  $copy
     * @param  list<string>  $temps
     */
    private function workshopLogoSrcFromCopy(?array $copy, array &$temps): ?string
    {
        return $this->coverImageSrcFromCopy(
            $copy,
            $temps,
            self::WORKSHOP_LOGO_CROP_WIDTH,
            self::WORKSHOP_LOGO_CROP_HEIGHT,
            self::WORKSHOP_LOGO_EMBED_SCALE,
        );
    }

    /**
     * @param  array{path: string, temporary: bool, content?: string}|null  $copy
     * @param  list<string>  $temps
     */
    private function coverImageSrcFromCopy(
        ?array $copy,
        array &$temps,
        int $width = self::COVER_CROP_WIDTH,
        int $height = self::COVER_CROP_HEIGHT,
        int $embedScale = 1,
    ): ?string {
        if ($copy === null) {
            return null;
        }

        if ($copy['temporary']) {
            $temps[] = $copy['path'];
        }

        $bytes = $copy['content'] ?? (is_file($copy['path']) ? file_get_contents($copy['path']) : false);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $cropped = $this->coverBytesCroppedToFrame($bytes, $width, $height, $embedScale);

        return $cropped !== null
            ? 'data:image/jpeg;base64,'.base64_encode($cropped)
            : $this->imageSrcFromCopy($copy, $temps);
    }

    private function coverBytesCroppedToFrame(string $bytes, int $width, int $height, int $embedScale = 1): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);

        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            imagedestroy($source);

            return null;
        }

        $targetRatio = $width / $height;
        $sourceRatio = $sourceWidth / $sourceHeight;

        if ($sourceRatio > $targetRatio) {
            $cropHeight = $sourceHeight;
            $cropWidth = (int) round($sourceHeight * $targetRatio);
            $cropX = (int) round(($sourceWidth - $cropWidth) / 2);
            $cropY = 0;
        } else {
            $cropWidth = $sourceWidth;
            $cropHeight = (int) round($sourceWidth / $targetRatio);
            $cropX = 0;
            $cropY = (int) round(($sourceHeight - $cropHeight) / 2);
        }

        return $this->resampleCroppedRegionToJpeg(
            $source,
            $cropX,
            $cropY,
            $cropWidth,
            $cropHeight,
            $width * $embedScale,
            $height * $embedScale,
        );
    }

    private function resampleCroppedRegionToJpeg(
        \GdImage $source,
        int $cropX,
        int $cropY,
        int $cropWidth,
        int $cropHeight,
        int $outputWidth,
        int $outputHeight,
    ): ?string {
        $frame = imagecreatetruecolor($outputWidth, $outputHeight);

        if ($frame === false) {
            imagedestroy($source);

            return null;
        }

        try {
            imagecopyresampled(
                $frame,
                $source,
                0,
                0,
                $cropX,
                $cropY,
                $outputWidth,
                $outputHeight,
                $cropWidth,
                $cropHeight,
            );

            ob_start();
            imagejpeg($frame, null, self::LETTERHEAD_JPEG_QUALITY);
            $jpeg = ob_get_clean();

            return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
        } finally {
            imagedestroy($source);
            imagedestroy($frame);
        }
    }

    /**
     * @param  array<string, array{path: string, temporary: bool, content?: string}>  $prefetched
     * @param  list<string>  $temps
     * @return list<array{invoice: Invoice, path: string, content?: string}>
     */
    private function invoiceCopiesFromPrefetched(Vehicle $vehicle, array $prefetched, array &$temps): array
    {
        $copies = [];

        foreach ($vehicle->maintenances as $maintenance) {
            foreach ($maintenance->invoices ?? [] as $invoice) {
                $filePath = (string) $invoice->file_path;
                if ($filePath === '') {
                    continue;
                }

                $copy = $prefetched[$filePath] ?? null;
                if ($copy === null) {
                    continue;
                }

                if ($copy['temporary']) {
                    $temps[] = $copy['path'];
                }

                $copies[] = [
                    'invoice' => $invoice,
                    'path' => $copy['path'],
                    'content' => $copy['content'] ?? null,
                ];
            }
        }

        return $copies;
    }

    /**
     * @param  list<array{invoice: Invoice, path: string, content?: string|null}>  $copies
     * @return list<array{filename: string, content: string, mime: string}>
     */
    private function invoiceAttachments(Vehicle $vehicle, array $copies): array
    {
        $attachments = [];
        $usedNames = [];
        $attachedIds = [];

        foreach ($copies as $copy) {
            $content = $copy['content'] ?? null;
            if (! is_string($content) || $content === '') {
                $content = is_file($copy['path']) ? file_get_contents($copy['path']) : false;
            }
            if (! is_string($content) || $content === '') {
                continue;
            }

            $filename = $this->uniqueAttachmentName(
                (string) $copy['invoice']->file_name,
                (string) $copy['invoice']->file_path,
                $usedNames
            );

            $attachments[] = [
                'filename' => $filename,
                'content' => $content,
                'mime' => str_ends_with(strtolower($filename), '.pdf')
                    ? 'application/pdf'
                    : 'application/octet-stream',
            ];
            $attachedIds[$copy['invoice']->id] = true;
        }

        $missing = [];

        foreach ($vehicle->maintenances as $maintenance) {
            foreach ($maintenance->invoices ?? [] as $invoice) {
                if (! isset($attachedIds[$invoice->id]) && (string) $invoice->file_path !== '') {
                    $missing[] = (string) ($invoice->file_name ?: $invoice->file_path);
                }
            }
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                'Não foi possível baixar as notas fiscais do storage: '.implode(', ', $missing)
            );
        }

        return $attachments;
    }

    /**
     * @param  list<string>  $usedNames
     */
    private function uniqueAttachmentName(string $fileName, string $path, array &$usedNames): string
    {
        $name = $fileName !== '' ? $fileName : basename($path);
        $base = pathinfo($name, PATHINFO_FILENAME) ?: 'nota';
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $candidate = $name;
        $i = 2;

        while (in_array($candidate, $usedNames, true)) {
            $candidate = $extension === ''
                ? $base.'-'.$i
                : $base.'-'.$i.'.'.$extension;
            $i++;
        }

        $usedNames[] = $candidate;

        return $candidate;
    }

    private function isPdfInvoice(Invoice $invoice): bool
    {
        $path = strtolower((string) $invoice->file_path);
        $name = strtolower((string) $invoice->file_name);

        return str_ends_with($path, '.pdf') || str_ends_with($name, '.pdf');
    }

    /**
     * @param  list<string>  $invoicePaths
     */
    private function mergePdfs(string $mainPdfContent, array $invoicePaths): string
    {
        $mergedPdf = new Fpdi;
        $tempMainPdf = tempnam(sys_get_temp_dir(), 'main_pdf_');
        file_put_contents($tempMainPdf, $mainPdfContent);

        try {
            $pageCount = $mergedPdf->setSourceFile($tempMainPdf);
            for ($i = 1; $i <= $pageCount; $i++) {
                $mergedPdf->AddPage();
                $tplId = $mergedPdf->importPage($i);
                $mergedPdf->useTemplate($tplId);
            }

            foreach ($invoicePaths as $invoicePath) {
                try {
                    $invoicePageCount = $mergedPdf->setSourceFile($invoicePath);
                    for ($i = 1; $i <= $invoicePageCount; $i++) {
                        $mergedPdf->AddPage();
                        $tplId = $mergedPdf->importPage($i);
                        $mergedPdf->useTemplate($tplId);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            return $mergedPdf->Output('', 'S');
        } finally {
            if (is_file($tempMainPdf)) {
                unlink($tempMainPdf);
            }
        }
    }
}
