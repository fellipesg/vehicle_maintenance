---
paths:
  - 'resources/views/legal/**'
  - 'app/Support/LegalDocument.php'
  - 'app/Http/Controllers/Web/LegalController.php'
---

# Legal pages

## Section ids come from LegalDocument
Termos de uso and Política de privacidade are parsed by App\Support\LegalDocument: each numbered heading ("7. Seus direitos") becomes a section with a stable id taken from the title slug without the number (#seus-direitos), suffixed -2, -3 only on a repeated title. Do not put the number into the id or renumber anchors by hand: links shared to a section must survive a new section being inserted above it. The table of contents (collapsible on phones, sticky column from lg) reads LegalDocument::sections(), and the text sits in the .doc-content reading column (56ch, 17–18px, line-height 1.8).

## A política de remoção é página legal, e o número dela é calculado
`/politica-de-remocao` (rota `legal.removals`, `LegalController::removals`) usa a **mesma**
`legal.document`: o texto está em `config('legal.removal_policy')` e a versão em
`removal_policy_version`, com seções numeradas e ids estáveis como os outros dois documentos.

O que ela tem de diferente é a variável opcional `$report`
(`App\Support\Suppression\RemovalReport::lastTwelveMonths()`), desenhada entre o cabeçalho e o
texto: "N registros removidos" nos últimos 12 meses, dividido por categoria de motivo. Nenhum outro
documento legal passa `$report`, e a view trata a ausência (`$report ?? null`) — não transforme isso
em obrigatório.

Três decisões do número, porque ele é publicado:

- vem da **trilha** (`maintenance_visibility_events`, `inspection_visibility_events`), não das
  colunas de estado: devolver um registro ao histórico zera o estado, e um registro que esteve três
  meses fora do ar foi removido de verdade;
- conta **registros, não atos**, com a categoria da remoção mais recente na janela. Total e divisão
  por categoria que não fecham são piores que número nenhum;
- é calculado a cada visita, sem cache: a trilha tem uma linha por supressão e por devolução de toda
  a história do produto, e são duas consultas pequenas. Se a tabela crescer, a conta sobe para o
  banco com índice em `occurred_at` — a forma pública de `RemovalReport` não muda.

O texto só afirma o que o código sustenta, pela régua que .ai/rules/seo.md aplica à `/sobre`: quem
remove (só a equipe, com responsável), as três situações (as três categorias do enum), como pedir, o
que fica gravado, o que o público passa a ver (o 410 e a lápide) e o que a remoção muda no histórico.
**Mudar o comportamento da supressão é mudar este texto no mesmo commit** — inclusive a parte que
promete recusar pedido de remover serviço que de fato aconteceu naquele carro.

## Bump de versão não força novo aceite
terms_version e privacy_version só aparecem nas páginas, na API e em user_vehicles.terms_version no aceite de cada veículo novo; trocar a versão não pede novo aceite de ninguém. Ao incluir cláusula nova, as seções seguintes mudam de número mas os ids (#seus-direitos) não.
