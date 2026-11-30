# NFS-e do Isabelle pelo Asaas

## Estado da migração

O Isabelle usa Laravel 12, Filament 5, MySQL e Nginx. O ambiente de desenvolvimento atende em `http://admin.institutoalvesneves.local:8006`. A URL administrativa de produção declarada no projeto é `https://admin.institutoalvesneves.com.br`.

Os pontos de entrada de Contratos, Contas a Receber e NFS-e usam a mesma ação Filament. A solicitação pode ter origem financeira local, mas o Asaas recebe somente o identificador do tomador em `customer`. O débito, a parcela e o pagamento permanecem no Isabelle. A migração acrescenta metadados e tabelas. Os PDFs e XMLs hexadecimais dos registros Geranet permanecem consultáveis pelas rotas assinadas, que agora também aplicam a política de visualização da nota. A ação de reenvio em lote foi removida do histórico.

A auditoria do banco local encontrou uma configuração fiscal, 21 códigos de serviço e zero notas locais. Os 21 códigos foram mantidos. O scheduler local foi iniciado para a conciliação. Todos estavam sem código de tributação nacional e requerem mapeamento. Há zero códigos confirmados como compatíveis e zero identificados como incompatíveis. Os 21 ainda aguardam validação de equivalência. Esse diagnóstico é do banco local.

## Configuração fiscal e teste de conexão

Em **Financeiro → NFSes**, administradores podem usar **Testar conexão com o Asaas** para consultar as informações fiscais, as capacidades municipais e o cadastro comercial no ambiente ativo. A emissão e o cancelamento consultam o Asaas diretamente.

| Origem | Campos |
| --- | --- |
| Cadastro comercial do Asaas | CNPJ, nome da empresa, endereço, telefone, município, código IBGE, UF e regime tributário |
| Informações fiscais do Asaas | E-mail fiscal, inscrição municipal, Simples Nacional, CNAE, regime especial, item de serviço, série e último RPS, lote, NBS, indicador de certificado, regime de apuração do Portal Nacional e município padrão de prestação |
| Configurações municipais do Asaas | Tipo de autenticação, suporte a cancelamento |
| Gestão local | Competência local, mapeamento por serviço e ambiente, alíquotas, retenções, deduções e dados condicionais do serviço |
| Conferência manual no painel | Portal emissor, série e sequência DPS e validade operacional do certificado |
| Legado Geranet | Credenciais da prefeitura, chave, frase secreta, certificado local, contador local de RPS e dados fiscais históricos |

A conta Sandbox respondeu com `useNationalPortal: true` em `GET /v3/fiscalInfo/`. O contrato público consultado não lista esse campo ou uma sequência DPS separada. Quando a API retorna o indicador, o Isabelle exige que ele esteja ativo. A API expõe `certificateSent`, que indica o cadastro do certificado. Confirme o emissor no painel antes de habilitar a flag correspondente. A aplicação exige a flag, o certificado informado e o IBGE `1709500` no cadastro comercial. O POST de troca do portal pode apagar configurações de acesso e serviço. A integração não executa esse POST.

Os campos de credenciais da prefeitura saíram da interface. Para retirar os segredos legados do ambiente e revogá-los, verifique antes se há jobs históricos ou outros processos que ainda dependem deles. O novo fluxo usa apenas a autenticação Asaas. Nenhum certificado é importado.

Referências de [informações fiscais](https://docs.asaas.com/reference/recuperar-informacoes-fiscais), [dados comerciais](https://docs.asaas.com/reference/recuperar-dados-comerciais), [portal emissor](https://docs.asaas.com/reference/configurar-portal-emissor-de-notas-fiscais) e [IBGE de Gurupi](https://www.ibge.gov.br/cidades-e-estados/to/gurupi.html).

## Códigos e tributação

Em **Configurações → Códigos De Serviço NFSe**, edite o código existente e use a seção do ambiente correspondente. Envie à contabilidade a descrição real do serviço e obtenha o valor exato de `municipalServiceCode`, o código de tributação nacional, deduções, retenções e alíquotas. Preencha NBS, situação e classificação tributária IBS/CBS, indicador de operação e situação de PIS/COFINS quando aplicáveis. Para habilitar o serviço, marque a conferência contábil. A seleção na emissão mostra os códigos ativos com mapeamento do ambiente. Os incompletos aparecem desabilitados com a indicação de configuração fiscal pendente. O backend valida novamente o mapeamento.

A ação **Validar código para o Asaas** consulta o catálogo nacional por código exato. A presença no catálogo confirma a existência do código. A adequação ao serviço, o código municipal e a autorização fiscal dependem da conferência e da emissão de homologação. O Portal Nacional não disponibiliza a lista municipal pelo endpoint convencional. Códigos antigos de quatro dígitos, itens LC 116 e códigos municipais não foram convertidos automaticamente. Cenários que pedem dados de imóvel ou referências a outras NFS-e exigem extensão do formulário e estão bloqueados. A competência local é guardada para histórico e `effectiveDate` define a data programada enviada ao Asaas.

Consulte o [guia de emissão](https://docs.asaas.com/docs/emitindo-notas-fiscais-de-servico), o [catálogo federal](https://docs.asaas.com/reference/listar-codigos-servicos-federais) e a [documentação oficial da Reforma Tributária para NFS-e](https://www.gov.br/nfse/pt-br/reforma-tributaria-do-consumo-adaptacao-da-nota-fiscal-de-servico-eletronica).

### Cadastro Sandbox do serviço NR-1

O banco local recebeu o serviço `1714` com a descrição `IMPLEMENTACAO DA NR-1 (SAUDE MENTAL)`, o nome municipal informado e NBS `1.2301.99.00`. A conta Asaas Sandbox confirmou Gurupi, Simples Nacional e certificado cadastrado. A listagem de serviços municipais retornou HTTP 400. O cadastro local foi feito com os dados informados do painel. Os 21 cadastros anteriores foram preservados.

O código municipal `1714` foi mantido como informado. O mapeamento nacional e os tributos estão pendentes de conferência. A tabela nacional lista arbitragem sob `171501`. A correspondência desse código com o serviço NR-1 precisa de confirmação contábil. [Tabela nacional de serviços](https://www.gov.br/nfse/pt-br/mei-e-demais-empresas/codigos-de-tributacao-nacional-nbs)

### Retenção de ISS por operação

No cadastro do cliente, em **Endereço**, registre se o tomador é substituto tributário de ISS em Gurupi conforme a conferência contábil. O cadastro pode ficar como não confirmado. A planilha de notas anteriores serve como indicação histórica por CNPJ. Ela não define a situação cadastral atual nem a retenção de uma nova nota.

Na emissão, confirme **ISS retido pelo tomador nesta nota**. O sistema apresenta a situação cadastral e o histórico do cliente como referência. A decisão da operação fica gravada na nota e é enviada ao Asaas em `taxes.retainIss`. O código de serviço continua fornecendo a alíquota do ISS e os parâmetros dos demais tributos. Solicitações locais anteriores à mudança e ainda sem envio precisam passar pela confirmação de retenção.

## Banco, filas e conciliação

A migration `2026_11_25_000001_add_asaas_nfse_integration.php` acrescenta provedor, ambiente, cliente, serviço, identificadores externos, referência única, situação, solicitação auditável e URLs à tabela `nfses`. Acrescenta mapeamentos separados a `nfse_service_codes` e cria `asaas_customers`, `asaas_fiscal_snapshots` e `asaas_invoice_events`. O rollback operacional preserva todas as tabelas fiscais.

1. O backend verifica os dados do cliente e do serviço. Emite um identificador local único por origem ou tentativa de formulário avulso.
2. O job verifica a conta e reaproveita um cadastro remoto pelo CPF/CNPJ quando há correspondência inequívoca. Divergências exigem revisão manual. A criação concorrente é controlada no banco por documento e ambiente.
3. Antes de agendar a nota, o backend registra `SUBMITTING` e o ID do cliente. Um resultado inconclusivo permanece nesse estado. O conciliador consulta `externalReference` ou o ID Asaas. O POST fiscal não é reenviado automaticamente.
4. O Asaas entrega o evento ao endpoint. O recebimento é deduplicado por ambiente e ID e confirmado após persistência. O conciliador usa a consulta atual da API e protege transições contra resultados atrasados.
5. A nota é emitida após `AUTHORIZED`. Para cancelamento, a aplicação verifica a capacidade municipal e grava o motivo apenas localmente. O resultado continua assíncrono. As rotas de documento exigem política de visualização, autenticação e URL assinada. O servidor busca documentos HTTPS no domínio Asaas sem encaminhar credenciais nem seguir redirects.

Os status remotos tratados são `SCHEDULED`, `SYNCHRONIZED`, `AUTHORIZED`, `ERROR`, `PROCESSING_CANCELLATION`, `CANCELED` e `CANCELLATION_DENIED`. Os status locais `QUEUED`, `SUBMITTING` e `LOCAL_ERROR` identificam a etapa anterior à confirmação do provedor. Para `SUBMITTING` e cancelamentos inconclusivos, confira o painel pelo identificador e acompanhe `nfse:reconcile-asaas`. Antes de autorizar qualquer reenvio manual, confirme que a primeira operação não gerou um documento. O cancelamento ou a atualização de registros legados deve ser avaliado com o emissor original.

O comando `php artisan nfse:reconcile-asaas` processa os eventos pendentes e faz a conciliação de notas. Está registrado para execução a cada minuto. A busca periódica de pendências usa intervalo de 15 minutos. HTTP 429 aciona uma pausa por ambiente. A ação **Consultar no Asaas** atualiza uma nota individual quando necessário.

### Endpoints externos

- `GET /v3/fiscalInfo/`, `GET /v3/fiscalInfo/municipalOptions`, `GET /v3/myAccount/commercialInfo/` e `GET /v3/fiscalInfo/federalServiceCodes`.
- `GET /v3/customers/{id}`, `GET /v3/customers?cpfCnpj=...` e `POST /v3/customers`.
- `POST /v3/invoices`, `GET /v3/invoices?externalReference=...`, `GET /v3/invoices/{id}` e `POST /v3/invoices/{id}/cancel`.
- **Agora** cria a nota e solicita o início do processamento via `POST /v3/invoices/{id}/authorize` para o mesmo identificador. Em produção, usa a data atual conforme orientação do suporte do Asaas. No Sandbox, mantém a data futura usada na homologação. A partir de três minutos, a conciliação pode repetir a autorização uma única vez após o Asaas confirmar que a nota continua agendada. **Agendar** segue a data escolhida. **Emitida** exige o resultado `AUTHORIZED` do Asaas.
- Para rejeições fiscais, consulte o motivo no painel Asaas. Depois de corrigir a causa, use **Tentar emissão novamente** na linha da nota. O Isabelle consulta o estado remoto antes de solicitar nova autorização para o mesmo identificador.
- A criação de webhook via API está disponível em `POST /v3/webhooks`. A configuração desta entrega usa o painel para identificar e editar o webhook existente sem afetar outros destinos.

## Sandbox local

No `.env`, use aspas simples ao colar a chave, mantendo o caractere `$` do prefixo. O host `https://api-sandbox.asaas.com/v3` é fixado pelo backend para impedir o encaminhamento da chave a um host configurado indevidamente.

```dotenv
ASAAS_ENVIRONMENT=sandbox
ASAAS_SANDBOX_API_KEY=
ASAAS_SANDBOX_WEBHOOK_TOKEN=
ASAAS_SANDBOX_NATIONAL_PORTAL_CONFIRMED=false
ASAAS_PRODUCTION_ENABLED=false
```

Depois de verificar o Portal Nacional no painel Sandbox, altere a flag de confirmação do Sandbox para `true`.

```bash
docker compose up -d
docker exec isabelle_app php artisan config:clear
docker exec isabelle_app php artisan migrate
docker exec isabelle_app php artisan route:list --path=api/webhooks
docker exec isabelle_app php artisan schedule:work
```

Execute o scheduler em um terminal dedicado ou via supervisor. Com driver de fila assíncrono, execute também `docker exec isabelle_app php artisan queue:work`. Para uma execução pontual, use `docker exec isabelle_app php artisan nfse:reconcile-asaas`. Se já houver scheduler ou worker ativo, reaproveite o processo existente.

### Cloudflare Tunnel e webhook

O proxy local aceita apenas POST para o webhook fiscal e encaminha para o Nginx do Isabelle na porta 8006. Em terminais separados:

```bash
python3 scripts/asaas-webhook-proxy.py
docker run --rm --name isabelle_asaas_tunnel --network host \
  cloudflare/cloudflared:latest tunnel --no-autoupdate --protocol http2 --url http://127.0.0.1:18006
```

É possível usar `cloudflared` nativo com os mesmos parâmetros. O endpoint público visto durante a verificação foi `https://studies-alabama-sufficient-courts.trycloudflare.com/api/webhooks/asaas/invoices`. Se o túnel reiniciar, substitua o host pelo novo endereço no webhook existente e reative a fila após confirmar os testes. Para hospedagem permanente, use domínio estável ou túnel nomeado.

1. No Asaas Sandbox, abra **Menu do usuário → Integrações → Webhooks → Criar Webhook**.
2. Nome **Isabelle NFS-e Sandbox**. Use a URL completa do túnel e o e-mail operacional de quem monitora a integração.
3. Selecione API v3 e envio sequencial. Use o valor de `ASAAS_SANDBOX_WEBHOOK_TOKEN` do `.env` como token, mantendo-o fora dos logs e do Git. O Asaas envia esse token em `asaas-access-token`.
4. Habilite o webhook e mantenha a fila de sincronização ativa. Selecione `INVOICE_CREATED`, `INVOICE_UPDATED`, `INVOICE_SYNCHRONIZED`, `INVOICE_AUTHORIZED`, `INVOICE_PROCESSING_CANCELLATION`, `INVOICE_CANCELED`, `INVOICE_CANCELLATION_DENIED` e `INVOICE_ERROR`.
5. Confira **Integrações → Logs de Webhooks** após cada teste. A confirmação esperada é HTTP 200. Se houver falhas, confira URL, token e proxy, corrija o problema e reative a fila. Use o reenvio disponível no painel e confira a conciliação local.

Referências de [configuração no painel](https://docs.asaas.com/docs/criar-novo-webhook-pela-aplicacao-web), [criação por API](https://docs.asaas.com/docs/criar-novo-webhook-pela-api) e [eventos de NFS-e](https://docs.asaas.com/docs/webhook-para-notas-fiscais).

## Testes e limitações

- Os testes automatizados usam SQLite em memória e respostas Asaas simuladas. Cobrem autenticação e duplicidade do webhook, isolamento contra produção, sincronização fiscal sem segredos, emissão avulsa, timeout, conciliação, situação antiga, montagem do formulário Filament, catálogo, cancelamento solicitado e proxy de PDF.
- A migration aditiva foi aplicada ao MySQL local. As 21 linhas de serviço permaneceram disponíveis.
- O teste público sintético pelo túnel confirmou HTTP 401 para POST sem token, HTTP 200 para POST autenticado e HTTP 404 na tentativa de acesso à tela administrativa.
- A conta Sandbox real, seus cadastros, a autorização, os documentos, o cancelamento e a entrega de eventos pelo Asaas dependem de chave Sandbox, cadastro do webhook, confirmação do Portal Nacional e do primeiro mapeamento tributário. O teste sintético confirma a conectividade e autenticação do endpoint.
- O Sandbox pode apresentar diferenças nas respostas e na disponibilidade de documentos. Verifique com os dados autorizados da conta antes do corte de produção. Os documentos legados podem ser lidos no formato existente. O envio de e-mail do fluxo antigo não foi integrado às notas Asaas.
- A suíte geral encontrou um teste genérico que espera HTTP 200 para `/`, rota que retornou HTTP 302.

## Checklist de produção e rollback

- Conclua a homologação e registre a autorização expressa para ativação.
- Na verificação da conta Sandbox, a API confirmou o Portal Nacional ativo e o suporte a cancelamento. O `.env` local foi configurado com `ASAAS_SANDBOX_NATIONAL_PORTAL_CONFIRMED=true`. Repita a conferência na conta de produção antes de definir `ASAAS_PRODUCTION_NATIONAL_PORTAL_CONFIRMED=true` no ambiente de produção.
- Confira portal emissor, certificado, série e sequência DPS, serviço, impostos e regime com a contabilidade. Faça backup e aplique a migration.
- Use `https://api.asaas.com/v3` e configure `ASAAS_PRODUCTION_API_KEY`, `ASAAS_PRODUCTION_WEBHOOK_TOKEN` e `ASAAS_PRODUCTION_NATIONAL_PORTAL_CONFIRMED=true`. O token deve ser distinto do Sandbox. Configure `APP_ENV=production`.
- Valide o endpoint estável do domínio declarado no projeto, `https://admin.institutoalvesneves.com.br/api/webhooks/asaas/invoices`, após a implantação. Configure um webhook próprio com a mesma lista de eventos e credenciais exclusivas.
- Configure supervisor, logs e alertas para fila pausada, conciliação pendente, falhas de autenticação e 429. Teste a conexão de produção e cadastre apenas os mapeamentos conferidos para essa conta.
- Com autorização, altere `ASAAS_ENVIRONMENT=production` e `ASAAS_PRODUCTION_ENABLED=true`, regenere a configuração e reinicie os processos. A primeira emissão real deve usar serviço efetivamente prestado e ter autorização própria.
- Em rollback, desative `ASAAS_PRODUCTION_ENABLED`, recarregue a configuração dos processos e interrompa novas solicitações. Preserve registros e referências, acompanhe operações remotas já aceitas e mantenha o histórico. Nenhum identificador Sandbox deve ser levado ao ambiente real.

O arquivo versionado `exemplo-emitir-webiss-gurupi-log-582.json` contém um campo de senha aparentemente preenchido. Confirme se foi usado em algum ambiente e, em caso positivo, rotacione a credencial e trate a exposição no histórico do Git.
