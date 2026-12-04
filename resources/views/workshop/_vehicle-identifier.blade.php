{{--
    Qual veículo o POST da etapa 1 vai receber: o campo oculto da Nova OS e da Nova vistoria, que são
    a mesma etapa 1 (App\Support\Workshop\WorkshopVehicleStep do lado do GET,
    App\Http\Controllers\Web\Concerns\ResolvesWorkshopVehicle do lado do POST).

    A chave é **como** a oficina achou o veículo, não o que a tabela `vehicles` tem hoje: busca por
    chassi devolve o chassi digitado, busca por placa devolve a placa digitada. Decidir pelo estado do
    veículo (`filled($vehicle->license_plate)`) punha o chassi do veículo no HTML sempre que o carro
    não tivesse placa atual — os 17 caracteres que .ai/rules/public-lookup.md trata como posse,
    entregues a quem só digitou uma placa antiga — e, de quebra, fazia o POST recusar o próprio
    veículo: `ResolvesWorkshopVehicle` trata chassi de carro com dono como erro de validação, não como
    autorização para anexar registro ao histórico dele.

    `$showsFullVehicle` chega explícito, como no resto da etapa 1, e falha fechado: sem ele vai a
    placa digitada, nunca a de hoje.
--}}
@if($chassis !== '')
    <input type="hidden" name="chassis" value="{{ $chassis }}">
@else
    <input type="hidden" name="license_plate" value="{{ ($showsFullVehicle ?? false) ? ($vehicle?->license_plate ?: $licensePlate) : $licensePlate }}">
@endif
