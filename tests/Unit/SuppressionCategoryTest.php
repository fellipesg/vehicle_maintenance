<?php

namespace Tests\Unit;

use App\Enums\SuppressionCategory;
use PHPUnit\Framework\TestCase;

/**
 * A pergunta que a categoria existe para responder: a supressão deixou uma lacuna no histórico
 * **daquele** veículo?
 *
 * Falso só no chassi errado, onde o registro nunca pertenceu ao carro — marcar lacuna ali seria ruído
 * para quem compra e injustiça com quem vende. Fraude confirmada e exigência legal deixam lacuna de
 * verdade: o registro existiu sobre aquele veículo e saiu.
 *
 * O teste é aqui, e não só na tela, porque é esta resposta que o marcador no histórico do chassi vai
 * consultar. Trocá-la silenciosamente inverteria o que o comprador lê.
 */
class SuppressionCategoryTest extends TestCase
{
    public function test_only_the_wrong_chassis_leaves_no_gap_in_the_history(): void
    {
        $this->assertFalse(SuppressionCategory::WrongChassis->leavesGapInHistory());
        $this->assertTrue(SuppressionCategory::ConfirmedFraud->leavesGapInHistory());
        $this->assertTrue(SuppressionCategory::LegalRequirement->leavesGapInHistory());
    }

    /**
     * Toda categoria tem rótulo e frase: o rótulo é o que a equipe escolhe no admin, a frase é o que a
     * conferência pública de um código removido explica. Caso novo sem os dois sai como string crua
     * numa página pública.
     */
    public function test_every_category_carries_a_label_and_a_sentence(): void
    {
        foreach (SuppressionCategory::cases() as $category) {
            $this->assertNotSame('', $category->label());
            $this->assertNotSame('', $category->hint());
            $this->assertStringEndsWith('.', $category->hint());
        }
    }
}
