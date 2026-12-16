<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\Workshop;
use App\Notifications\VehicleInspectionDisputedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O aviso que a oficina recebe quando o proprietário contesta um laudo dela.
 *
 * O que este teste guarda é a veracidade do texto, como o irmão de OS
 * (Tests\Unit\MaintenanceDisputedNotificationTest). Contestar **marca** e não esconde
 * (`.ai/rules/inspections.md`): o laudo segue na ficha e na conferência pública, o código continua
 * respondendo (só a supressão da equipe o leva a 410) e quem tira de circulação é a equipe.
 *
 * E o texto tem de cobrir os **dois** casos. A oficina emissora pode excluir o próprio laudo
 * (VehicleInspectionPolicy::canChange), então terminar em "corrija ou exclua o laudo" leva quem
 * vistoriou de verdade a apagar o "Reprovado" que o comprador precisava ler — a supressão
 * unilateral que o fluxo recusa dar ao proprietário, obtida por engano pelo outro lado.
 */
class VehicleInspectionDisputedNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_says_the_report_stays_public_and_keeps_the_code(): void
    {
        $body = $this->mailBody();

        $this->assertStringContainsString('continua no histórico do veículo e na conferência pública', $body);
        $this->assertStringContainsString('não suspende o laudo nem revoga o código', $body);
    }

    public function test_mail_never_claims_the_report_was_suppressed(): void
    {
        $body = $this->mailBody();

        $this->assertStringNotContainsString('sai de circulação', $body);
        $this->assertStringNotContainsString('não aparece', $body);
    }

    /**
     * A vistoria que aconteceu de verdade não se corrige nem se exclui: é o caso em que a oficina
     * tem o serviço feito e o pedido do cliente é só o laudo não constar.
     */
    public function test_mail_separates_a_mistake_from_an_inspection_that_happened(): void
    {
        $body = $this->mailBody();

        $this->assertStringContainsString('Se foi engano', $body);
        $this->assertStringContainsString('Se a vistoria foi feita mesmo, não altere nada', $body);
        $this->assertStringContainsString('guarde a ordem de serviço', $body);
    }

    public function test_mail_carries_the_reason_and_the_brand_salutation(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create(['name' => 'Ana Oficina']);
        $mail = (new VehicleInspectionDisputedNotification($this->report(), 'Chassi divergente.'))->toMail($workshopUser);

        $this->assertSame('RevisaLog', $mail->salutation);
        $this->assertStringContainsString(
            'O que o proprietário informou: Chassi divergente.',
            implode(' ', array_merge($mail->introLines, $mail->outroLines)),
        );
    }

    private function mailBody(): string
    {
        $workshopUser = User::factory()->asWorkshop()->create();
        $mail = (new VehicleInspectionDisputedNotification($this->report()))->toMail($workshopUser);

        return implode(' ', array_merge($mail->introLines, $mail->outroLines));
    }

    private function report(): VehicleInspection
    {
        $vehicle = Vehicle::factory()->create();

        return VehicleInspection::factory()->create([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => Workshop::factory()->create()->id,
            'owner_disputed_at' => now(),
        ]);
    }
}
