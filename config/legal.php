<?php

return [

    'company' => [
        // Preencher quando a empresa estiver constituída: aparece no rodapé (© e CNPJ).
        'legal_name' => env('LEGAL_COMPANY_NAME'),
        'cnpj' => env('LEGAL_COMPANY_CNPJ'),
    ],

    'support_email' => env('MAIL_SUPPORT_ADDRESS', env('MAIL_REPLY_TO_ADDRESS', 'suporte@revisalog.com.br')),

    'terms_version' => '2026-11-18',

    'privacy_version' => '2026-11-25',

    'removal_policy_version' => '2026-12-03',

    // A política de remoção de registros (/politica-de-remocao). Ela só afirma o que o código
    // sustenta — quem remove, em que situações, o que fica gravado e o que o público passa a ver —,
    // pela mesma régua de .ai/rules/seo.md para a página /sobre: nada de prazo, comitê ou processo
    // que ninguém executa. Mudar o comportamento da supressão é mudar este texto no mesmo commit.
    'removal_policy' => <<<'TEXT'
Política de remoção de registros — RevisaLog

O histórico do RevisaLog pertence ao veículo, e um registro não sai dele porque alguém não gostou do que está escrito ali. Existem, porém, situações em que manter o registro publicado seria manter no ar um erro ou uma fraude. Esta página diz quais são essas situações, quem decide, o que fica gravado e o que o público passa a ver no lugar.

1. Quem pode remover
Somente a equipe do RevisaLog, pela área de administração, e com uma pessoa identificada na decisão. O proprietário do veículo, a oficina que emitiu o documento e o lojista não têm essa alavanca, de propósito: quem tem interesse em esconder um registro não pode ser quem o esconde. Não existe remoção automática.

2. O que o proprietário pode fazer
O proprietário atual pode contestar um registro. Ele continua no histórico, na consulta pública, na busca por placa e no PDF, agora com a marca "Contestado pelo proprietário", e a oficina que o emitiu é avisada, porque é ela quem pode corrigir o que assinou. Contestar acrescenta a réplica do dono ao histórico; não apaga a afirmação da oficina. O texto que o dono escreve fica com ele, com a equipe e com a oficina emissora, e não é publicado.

3. Em que situações a equipe remove
São três, e a equipe escolhe uma delas em cada remoção:
- Chassi errado: o registro não era deste veículo, foi emitido ou lançado no chassi errado. Aqui não há lacuna no histórico do carro, porque o registro nunca foi dele.
- Fraude confirmada: a equipe analisou e confirmou que o registro é falso.
- Exigência legal: ordem judicial, ou pedido de remoção que a empresa decidiu honrar, incluindo pedido de titular de dados pessoais com base na LGPD.
Fora dessas três, não removemos. Pedido para tirar do histórico um serviço que de fato aconteceu naquele carro — a retífica de motor antes da revenda, por exemplo — é recusado.

4. Como pedir
Escreva para suporte@revisalog.com.br ou use a página de contato, descrevendo o veículo, o registro e o motivo. Pedido de titular de dados pessoais segue o prazo de resposta da Política de privacidade. A análise é feita por uma pessoa da equipe: o pedido, por si, não remove nada.

5. O que fica gravado
Cada remoção e cada devolução grava uma linha própria, que não pode ser editada nem apagada: quem decidiu, quando, a categoria e o motivo escrito. Devolver o registro ao histórico não apaga que ele esteve fora do ar. É essa trilha que permite auditar a própria remoção, e é por isso que ela existe separada das colunas que o site lê.

6. O que o público vê depois
- O código impresso no documento (o Selo da oficina ou o laudo de vistoria cautelar) continua respondendo na conferência pública: ele diz que o código existiu e em que mês o registro foi removido. Não devolvemos "código não encontrado" para um documento que existiu, porque quem está com ele na mão leria isso como "este documento é falso".
- A ficha do veículo e o PDF do histórico anotam quantos registros foram removidos e quando foi a remoção mais recente, sem nada do conteúdo. Essa anotação não aparece quando a categoria foi chassi errado: ali não há lacuna no histórico daquele carro.
- Em nenhuma dessas páginas aparece a categoria, o motivo escrito, quem decidiu ou o que o documento dizia. Isso é análise interna sobre um carro que pode estar à venda.

7. O que a remoção muda no histórico
O registro sai da consulta pública, da ficha do veículo e do PDF. Sendo uma ordem de serviço, ela também deixa de contar para a quilometragem do veículo, inclusive como piso para os registros seguintes; o laudo de vistoria nunca contou. A oficina que assinou o laudo continua vendo o próprio documento, porque é ela quem corrige o que emitiu. A equipe continua vendo tudo.

8. Números
Quantos registros a equipe removeu nos últimos 12 meses está no começo desta página, contado a cada visita. O número é agregado: não identifica veículo, proprietário nem oficina.

9. Contato
suporte@revisalog.com.br ou a página de contato em revisalog.com.br/contato.
TEXT,

    'terms_of_use' => <<<'TEXT'
Termos de Uso — RevisaLog

Estes termos regem o uso da plataforma RevisaLog (revisalog.com.br), que registra o histórico de manutenções vinculado ao veículo (chassi/VIN), e não à conta do proprietário.

1. Responsabilidade pelas informações
Ao cadastrar veículos, quilometragens, datas de manutenção, notas fiscais e demais dados, você declara que as informações são verdadeiras e de sua responsabilidade como proprietário ou representante autorizado.

2. Quilometragem e datas
A quilometragem informada deve refletir o hodômetro do veículo no momento do registro. Manutenções devem ser registradas com a quilometragem e a data corretas. O sistema utiliza esses dados para compor o histórico do veículo.

3. Isenção de responsabilidade
A RevisaLog atua como repositório do histórico informado pelos usuários. Não verificamos, em regra, a veracidade dos dados, não garantimos a completude do histórico e não nos responsabilizamos por informações falsas, incompletas ou desatualizadas fornecidas por terceiros. Selos de oficina identificam registros feitos pela oficina cadastrada; registros declarados pelo dono ou lojista não passam por essa verificação.

4. Uso do histórico
O histórico exportado ou consultado reflete exclusivamente o que foi registrado na plataforma. Decisões de compra, venda, revisão ou garantia devem considerar fontes adicionais e inspeção presencial quando aplicável.

5. Notas fiscais e documentos
Documentos enviados (NF-e, DANFE, CRLV) são de responsabilidade de quem os anexa. O parse automático pode conter imprecisões; confira sempre os dados antes de salvar.

6. Oficinas
A oficina que registra um serviço pelo chassi, num veículo cujo proprietário ainda não tem conta, declara que informou o cliente sobre o registro, que tem base legal para registrar o serviço e que não vai colocar dados pessoais do cliente (nome, CPF, telefone, endereço ou placa) em campos de texto livre. Além da nota fiscal do serviço e das fotos do próprio serviço, não deve anexar outros documentos. Notas fiscais e fotos de um veículo sem proprietário ficam visíveis apenas à oficina até o proprietário aceitá-las, e a oficina é responsável pelo que anexa e por convidar o cliente apenas pelos canais previstos na plataforma.

7. Comentários no blog
Só contas cadastradas comentam nos artigos do blog. Quem comenta é responsável pelo que escreve: não publique conteúdo ofensivo, discriminatório ou ilegal, spam, propaganda ou links suspeitos, nem dados pessoais de outras pessoas (nome completo, telefone, e-mail, CPF, placa ou endereço). Comentários com link passam por revisão antes de aparecer. O RevisaLog pode ocultar ou remover qualquer comentário que descumpra estas regras, sem aviso prévio, e você pode excluir os seus a qualquer momento.

8. Contato
Dúvidas, solicitações e reclamações: suporte@revisalog.com.br ou a página de contato em revisalog.com.br/contato.

9. Aceite
Ao marcar que leu e aceita estes termos, você confirma ciência das condições acima e concorda em mantê-las atualizadas conforme alterações futuras publicadas nesta versão.
TEXT,

    'privacy_policy' => <<<'TEXT'
Política de Privacidade — RevisaLog

Esta política descreve como a RevisaLog (revisalog.com.br) trata dados pessoais, para quê e quais são os seus direitos, em linha com a Lei Geral de Proteção de Dados (LGPD, Lei nº 13.709/2018).

1. Controlador e contato
O tratamento é feito pela RevisaLog, identificada no rodapé do site. Para exercer seus direitos ou tirar dúvidas sobre privacidade, escreva para suporte@revisalog.com.br ou use a página revisalog.com.br/contato com o assunto "Privacidade e dados pessoais (LGPD)".

2. Dados que coletamos
- Conta: nome, e-mail, senha (armazenada de forma irreversível), telefone e CPF/CNPJ quando informados e, quando você entra com Google, Facebook ou X, o identificador fornecido por esse provedor.
- Endereço: CEP, logradouro, cidade e estado, e as coordenadas geográficas derivadas do endereço (usadas para localizar oficinas).
- Veículos e histórico: chassi, placa, RENAVAM, marca, modelo, ano, quilometragem, manutenções, fotos, garantias, notas fiscais (NF-e/DANFE) e CRLV enviados por você.
- Uso do serviço: notificações (e-mail e no aplicativo), tokens de dispositivo para aviso push e registros técnicos de acesso (IP, data e hora), mantidos por 6 meses conforme o Marco Civil da Internet.
- Contato: nome, e-mail e mensagem enviados pela página de contato.
- Comentários no blog: o texto que você escreve num artigo. Ele aparece publicamente com o seu primeiro nome e a inicial do último sobrenome (por exemplo, "Felipe G."), nunca com o nome completo nem o e-mail. Comentários com link só aparecem depois de revisados e podem ser ocultados ou removidos pela equipe se descumprirem os Termos de Uso.
- Navegação nas páginas públicas (início, blog, consulta de selo, contato, login e cadastro): páginas visitadas, origem do acesso, tipo de aparelho e navegador, cidade aproximada e cliques em links, medidos pelo Google Analytics. As áreas logadas (Início do usuário, oficina, lojista e administração) não são medidas.
- Anúncios no blog: as páginas do blog exibem anúncios do Google AdSense. O Google recebe o endereço da página, dados do aparelho e do navegador e o endereço IP para escolher e medir os anúncios; com o seu aceite, usa também cookies de publicidade para personalizá-los. Os anúncios aparecem só no blog, nunca nas áreas logadas, na consulta de veículos ou na conferência de selos.
- Aplicativo iOS e medição de anúncios: o aplicativo para iPhone usa o SDK da Meta (Facebook), que recebe a instalação e as aberturas do aplicativo, o fato de que uma conta foi criada e o fato de que um veículo foi cadastrado ou vinculado à conta (só o fato: nunca placa, chassi, RENAVAM, nome, e-mail nem documentos), dados técnicos do aparelho e do aplicativo (modelo, versão do sistema, versão do aplicativo, endereço IP e um identificador gerado pelo próprio SDK) e, somente se você permitir no pedido de rastreamento do iOS, o identificador de publicidade do aparelho (IDFA). Se você recusar, a medição continua sem o IDFA.
- Oficinas (prospecção): nome da empresa, e-mail comercial, telefone e endereço publicados no cadastro público de CNPJ da Receita Federal.

3. Para que usamos
- Prestar o serviço: manter o histórico de manutenções vinculado ao veículo, gerar relatórios em PDF e permitir a consulta por placa, chassi ou RENAVAM (execução de contrato).
- Segurança: autenticação, verificação em duas etapas, prevenção de fraude e de abuso (legítimo interesse).
- Comunicação: lembretes de manutenção, avisos de garantia e respostas a solicitações (execução de contrato e legítimo interesse).
- Cumprir obrigações legais e regulatórias, incluindo a guarda de registros de acesso.
- Entender como o site é usado: medir visitas e cliques nas páginas públicas, de forma agregada, para melhorar o site e saber quais canais trazem visitantes (legítimo interesse). Não usamos os dados dessa medição do site para publicidade nem para criar perfis de pessoas.
- Medir e melhorar as campanhas de anúncios da própria RevisaLog na Meta, a partir dos eventos do aplicativo iOS descritos na seção 2 (legítimo interesse). O identificador de publicidade (IDFA) só é usado com o seu consentimento, dado no pedido de rastreamento do iOS, e você pode retirá-lo a qualquer momento em Ajustes → Privacidade e Segurança → Rastreamento.
- Manter o blog: exibir anúncios do Google AdSense nas páginas do blog (legítimo interesse) e, só se você aceitar no aviso de cookies, anúncios personalizados (consentimento, que você pode retirar a qualquer momento).
- Convidar oficinas: usamos dados públicos do cadastro de CNPJ da Receita Federal (nome da empresa, e-mail comercial e telefone) para convidar oficinas mecânicas a conhecer o RevisaLog, com base no legítimo interesse (LGPD, art. 7º, IX). Enviamos no máximo duas mensagens por oficina. Você pode recusar qualquer mensagem pelo link que ela traz ou escrevendo para suporte@revisalog.com.br, e a recusa é permanente: não escrevemos mais para esse e-mail.

4. O histórico fica com o veículo
O histórico de manutenções é vinculado ao veículo (chassi/VIN), não ao proprietário. Quando o veículo muda de dono, o novo proprietário passa a ver os registros de manutenção anteriores, mas não os seus dados pessoais de cadastro (nome, e-mail, telefone, documento ou endereço).

5. Registros de oficinas em veículos sem conta
Uma oficina pode registrar um serviço pelo chassi num veículo cujo proprietário ainda não tem conta no RevisaLog. Nesse caso:
- Criamos o veículo apenas com chassi, marca, modelo e ano. Não guardamos placa, RENAVAM, nome, CPF, telefone nem endereço do proprietário. Esse registro mínimo (data, quilometragem, tipo de serviço, peças e nome da oficina) se apoia no legítimo interesse (LGPD, art. 7º, IX) de manter o histórico do veículo.
- Notas fiscais e fotos podem conter dados pessoais (nome, CPF, endereço, placa, pessoas). Por isso ficam como anexos pendentes: só a oficina os vê, nunca aparecem na consulta pública, no histórico nem para outras contas, e só entram no histórico se o proprietário, com a propriedade confirmada pelo CRLV-e, aceitar. Anexos não aceitos em 90 dias são apagados automaticamente; se o proprietário recusar, são apagados na hora.
- Quando o proprietário chega, ele escolhe: vincular o registro ao seu histórico, aceitar ou não os anexos e ocultar o registro do histórico público (direito de oposição, LGPD, art. 18, § 2º). Ele pode mudar o ocultar e revogar o consentimento dos anexos depois, e os arquivos são apagados.
- Para avisar o cliente, a oficina pode enviar um convite por WhatsApp, do próprio celular dela (não guardamos o telefone), ou por e-mail. No e-mail enviamos uma única mensagem por serviço, guardamos apenas uma marca irreversível (hash) do endereço para não repetir o envio e respeitamos o pedido de não receber mais mensagens, que é permanente. O convite nunca inclui placa nem chassi.

6. Compartilhamento
Não vendemos seus dados. Compartilhamos apenas o necessário com:
- Oficinas e lojistas, que veem os dados do veículo e das manutenções no contexto do serviço;
- Prestadores de infraestrutura que operam em nosso nome: Laravel Cloud (hospedagem), Cloudflare (rede, DNS, armazenamento de arquivos e recebimento de e-mail), Resend (envio de e-mail), Google Firebase (notificações push), Google Analytics (medição de uso das páginas públicas), Google AdSense (anúncios no blog), Meta (SDK do Facebook no aplicativo iOS, para medir os anúncios da RevisaLog) e OpenStreetMap/Nominatim (geolocalização de endereços);
- Autoridades públicas, quando exigido por lei ou ordem judicial.
Alguns desses prestadores armazenam dados fora do Brasil, com as salvaguardas previstas no art. 33 da LGPD.

7. Conservação
Mantemos os dados enquanto a conta estiver ativa e o histórico do veículo for necessário ao serviço, ou pelo prazo exigido por lei. Você pode excluir a conta no aplicativo (Configurações → Excluir conta), em "Minha conta" no site, ou pela página revisalog.com.br/excluir-conta, que envia um link de confirmação válido por 1 hora. A exclusão pelo aplicativo e por "Minha conta" pede a sua senha atual; quem entra pelo Google ou pela Apple usa a página com link de confirmação, porque nunca escolheu uma senha. Os comentários do blog ficam até você excluí-los ou excluir a conta. Ao excluir a conta, apagamos ou anonimizamos os dados pessoais, exceto os que precisamos manter por obrigação legal.

O que sai na hora: nome, e-mail, telefone, CPF/CNPJ, endereço e coordenadas, foto de perfil, senha e identificador do provedor social, os vínculos entre você e seus veículos, os tokens de acesso do aplicativo e de aviso push, as suas sessões abertas em qualquer aparelho, as notificações que você recebeu na plataforma, os comentários que você escreveu no blog (também podem ser excluídos por você, um a um, a qualquer momento), os relatórios em PDF que você gerou (registro e arquivo) e a cópia do seu contato que a loja tenha declarado ao registrar uma consignação.

O que permanece: os registros de manutenção do veículo, inclusive as notas fiscais e as fotos do serviço, ainda que tenha sido você quem os anexou. Eles são prova do serviço feito naquele chassi, não cadastro de quem os declarou, e é esse histórico que acompanha o carro para o próximo proprietário. Depois da exclusão, esses registros não identificam mais você: ficam ligados ao veículo, sem nome, e-mail, telefone ou documento. Se você entende que um documento ou uma foto específica expõe dado pessoal seu que não deveria continuar ali, peça a remoção pelo suporte (art. 18 da LGPD) e analisamos caso a caso. Anexos de serviços registrados por oficina em veículo sem conta seguem a regra própria da seção 5.

8. Seus direitos
Você pode solicitar confirmação de tratamento, acesso, correção, anonimização, bloqueio ou eliminação, portabilidade, informação sobre compartilhamentos e revogação de consentimento, quando aplicável. No aplicativo, a exclusão da conta está em Configurações → Excluir conta. Envie o pedido para suporte@revisalog.com.br; respondemos em até 15 dias. Você também pode reclamar à Autoridade Nacional de Proteção de Dados (ANPD).

9. Segurança
Usamos conexão criptografada (HTTPS), senhas armazenadas de forma irreversível, verificação em duas etapas e controle de acesso por perfil. Nenhum sistema é isento de risco; se houver um incidente relevante, avisaremos você e a ANPD. Evite reutilizar senhas e proteja o acesso à sua conta.

10. Cookies
Usamos cookies essenciais para manter a sua sessão e proteger os formulários. Nas páginas públicas, usamos também cookies de medição do Google Analytics (_ga e similares, guardados por até 2 anos) para contar visitas e cliques de forma agregada. Eles não são usados nas áreas logadas. No blog, o Google AdSense exibe anúncios. Cookies de publicidade e anúncios personalizados só são usados se você aceitar no aviso de cookies do blog; se recusar, ou se o seu navegador enviar o sinal Global Privacy Control, os anúncios continuam, sem personalização. Guardamos a sua escolha no cookie rl_ads_consent por 1 ano; para mudar de ideia, apague esse cookie nas configurações do navegador e o aviso volta a aparecer. Você pode bloquear ou apagar qualquer desses cookies nas configurações do navegador sem perder o acesso ao site.

11. Alterações
Esta política pode ser atualizada. A versão vigente, com a data, é a publicada em revisalog.com.br/privacidade; em caso de mudança relevante, avisaremos você.
TEXT,

];
