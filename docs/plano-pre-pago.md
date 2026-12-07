# Plano pré-pago — especificação de implementação

## Regras aprovadas
- A Partner API fica fora do escopo atual do Plano Pré-Pago. Sua inclusão poderá ser avaliada em uma etapa futura.
- Modalidade independente da recorrência; taxa única de ativação, sem mensalidade ou fidelidade.
- Um número e duas vagas de usuário inicialmente.
- Recarga inicial opcional, podendo integrar o mesmo Pix da ativação com composição discriminada.
- Apenas Pix para ativação, recargas e vagas adicionais. Não alterar meios de pagamento dos planos recorrentes.
- Créditos adquiridos acumulativos, sem expiração enquanto cadastro ativo. Sem saldo negativo para novos envios.
- Trial atual preservado (7 dias ou 200 mensagens); pré-pago disponível na escolha posterior.
- Vagas adicionais adquiridas por pagamento único, reutilizáveis. Reembolso somente até sete dias do pagamento e se nunca ocupadas, ressalvados direitos legais. Registrar primeira ocupação permanentemente, inclusive reativação.
- Cobrar tentativa efetiva originada pelo sistema (disparo, campanha, central de conversas), inclusive falha Meta. Na Central de Conversas, contabilizar todo envio, incluindo reações, mídia e localização, pelo preço configurado por tentativa. Não cobrar mensagens externas App/Web, sincronização, recebimento ou confirmação de status. Retentativa automática da mesma operação não duplica débito.
- Cancelamento: bloquear novos envios, resolver operações em trânsito, liberar reservas não utilizadas, apurar saldo adquirido e devolver mediante aprovação administrativa. Preservar histórico.
- Migração para Básico/Profissional: aplicar os descontos da cobrança e abater o saldo remanescente do valor a pagar em cada mensalidade até zerar. Cobrar externamente apenas a diferença. A migração não gera devolução em dinheiro.
- NFS-e por pagamento mediante solicitação, observadas obrigações fiscais; discriminação sugerida pela composição e editável pelo administrador antes da emissão. O valor também é editável pelo administrador e deve vir preenchido com o valor efetivamente pago, após créditos e descontos do sistema. Persistir o valor e o texto efetivamente usados e impedir duplicidade.
- Publicação somente após homologação; não habilitar contratação durante desenvolvimento.

## Arquitetura e invariantes
Carteira em centavos inteiros, com saldo disponível e reservado, ledger imutável, lotes de origem por pagamento e alocação FIFO. Todas as movimentações atômicas na mesma conexão/transação InnoDB, com bloqueio por cliente e chaves de idempotência únicas. Não confundir saldo pré-pago com consumo mensal ou descontos. Reservar custo total de campanhas; congelar preço por operação; liberar apenas reservas não consumidas. Tratar resultado externo ambíguo sem reenvio cego: banco e API Meta não compartilham transação. Registrar estados de tentativa e reconciliar interrupções. Webhook de entrega não estorna créditos.

Cobrança Pix confirmada deve ser validada por identidade, valor e finalidade; eventos repetidos não duplicam crédito. Recarga pendente/vencida não suspende acesso. Reversões financeiras devem bloquear novas operações quando necessário e preservar trilha de auditoria. Na aprovação do reembolso de saldo, reservar o valor antes da transferência manual e baixar a reserva somente após o registro da confirmação e da referência externa. Migração deve impedir uso simultâneo da carteira em disparos e mensalidades.

## Etapas
1. Inspecionar migrations e convenções de testes; adicionar esquema compatível, parâmetros e serviço de carteira isolado.
2. Integrar ativação, composição e recarga Pix com FinanceiroWorkflowService e AsaasService; excluir recorrência e inadimplência por recarga.
3. Centralizar limite efetivo e ocupação de vagas adicionais.
4. Auditar todos os caminhos de envio (DisparoController, CampanhaController, WorkerService, ConversaController, MetaService e webhooks); integrar autorização, reservas e débitos.
5. Cancelamento, reembolsos e migração com abatimento.
6. Interfaces, contratação, extrato e NFS-e (NfseController, NfseEmissionService, persistência e view).
7. Homologação e regressão antes de publicação.

## Valores de lançamento

| Item | Valor | Campo em `planos` |
| --- | ---: | --- |
| Ativação única | R$ 79,90 | `PLA_AtivacaoCentavos = 7990` |
| Tentativa de envio | R$ 0,10 | `PLA_DisparoCentavos = 10` |
| Recarga mínima | R$ 10,00 | `PLA_RecargaMinimaCentavos = 1000` |
| Vaga adicional | R$ 25,00 | `PLA_UsuarioAdicionalCentavos = 2500` |

As tarifas da Meta são cobradas separadamente.

## Oferta na landing e no Financeiro

A landing apresenta o Pré-Pago como uma opção sem mensalidade para envios eventuais. Os planos mensais mantêm seus preços e franquias próprios. Os preços do Pré-Pago vêm do mesmo cadastro usado no Financeiro. O explicativo de utilização é compartilhado pelas duas telas.

A oferta só aparece quando `PRE_PAGO_CONTRATACAO_HABILITADA=true` e existe um plano pré-pago ativo, público e com valores válidos. Clientes elegíveis contratam no Financeiro após a avaliação. O link público leva ao cadastro para iniciar a avaliação, e clientes existentes podem entrar na própria conta.

Antes da abertura pública, conferir o cadastro comercial, o Pix confirmado pelo webhook e o débito dos envios reais. A abertura usa a configuração e o cadastro de plano existentes.

## Validação da publicação

Validar a origem dos eventos de coexistência e conferir a primeira confirmação automática de Pix pelo webhook do Asaas e os primeiros envios reais com uma conta de teste. Manter a oferta pública desativada durante a conferência inicial.

## Estado da branch de desenvolvimento

- A carteira, os lotes FIFO e as operações de reserva, débito e liberação foram implementados. O fluxo de tentativas registra o resultado da chamada externa, preserva o preço unitário da operação e retém o encerramento enquanto houver resultado incerto.
- O fluxo Pix interno preserva a composição original por cobrança e valida valor, cliente Asaas, referência e meio de pagamento antes da liquidação. A oferta pós-trial no Financeiro e seu formulário dependem de `PRE_PAGO_CONTRATACAO_HABILITADA`, desativada por padrão. Apenas planos pré-pagos ativos e marcados como públicos aparecem nessa oferta. A homologação do Asaas deve validar o formato dos eventos e o cenário de criação externa com resposta perdida.
- Clientes pré-pagos ativos podem gerar Pix para recarga avulsa e vaga adicional pelo Financeiro. A tela Usuários oferece acesso à compra de vaga ao atingir o limite. A compra permite várias vagas em um único Pix, com preço unitário e quantidade gravados na cobrança. A confirmação libera as vagas individualmente. O mesmo envio de formulário reutiliza a cobrança existente.
- A gestão de usuários considera as vagas adquiridas, registra a primeira ocupação na entrada ou reativação e preserva esse registro durante a reutilização. A aprovação da devolução retira a vaga do limite de usuários e exige que ela nunca tenha sido ocupada e que a compra tenha ocorrido há até sete dias.
- A emissão manual da NFS-e recebe a discriminação editável, sugere a composição do Pix e persiste a descrição efetiva na reserva de processamento. Uma DPS já reservada conserva o texto utilizado.
- A Central de Conversas debita uma tentativa por chamada de envio ao WhatsApp, depois das validações locais, incluindo texto, template, mídia e reações. Upload isolado e eventos recebidos não passam pelo débito. Respostas ambíguas permanecem para conciliação.
- A fila de disparos manuais usa uma referência estável por item. A recuperação reaproveita a confirmação já registrada e bloqueia novo envio automático quando houver recusa registrada ou resultado incerto. Envios debitados na carteira ficam fora do consumo recorrente.
- As campanhas reservam o valor integral na criação e debitam por item da fila. O worker libera o saldo não utilizado em campanhas canceladas ou finalizadas após a resolução das tentativas em trânsito. Os disparos diretos e testes de campanha também passam pelo débito por tentativa.
- O extrato do cliente pré-pago apresenta os saldos e a paginação por movimento.
- A solicitação de cancelamento no Financeiro suspende o cadastro, encerra campanhas e apura o saldo após a conciliação das tentativas e cobranças Pix abertas. Um Pix emitido antes do cancelamento pode ser confirmado durante a conciliação sem reativar o cadastro.
- A carteira registra abatimentos por cobrança sobre o valor após descontos, preserva a origem FIFO e calcula o valor restante a pagar. A migração para Básico ou Profissional pode ser solicitada no Financeiro por um administrador do cliente pré-pago ativo e aplica a carteira às mensalidades até esgotá-la. Cobertura integral quita localmente, e o Asaas recebe apenas o valor restante nas coberturas parciais.
- O serviço de devolução de saldo registra o administrador que aprovou, reserva o valor apurado e só baixa a reserva após confirmar o valor e registrar a referência externa da devolução.
- O Financeiro Administrativo lista os cancelamentos solicitados e permite abrir os detalhes, apurar, aprovar e registrar uma devolução confirmada externamente.
- As transferências de devolução são realizadas manualmente fora do sistema. A integração de devoluções com o Asaas fica fora do escopo desta etapa.
- O Financeiro Administrativo também registra as devoluções de vagas pagas externamente. A homologação ponta a ponta permanece pendente.

O teste de integração usa MariaDB/MySQL descartável, vazio e com prefixo `test_pre_pago_`. Execute `php tests/CreditosPrePagoMysqlTest.php` com `PRE_PAGO_TEST_DSN`, `PRE_PAGO_TEST_USER` e `PRE_PAGO_TEST_PASSWORD`. O teste usa um gateway Asaas simulado.

### Homologação da contratação em localhost

Use a branch em uma instalação com banco de testes, um plano pré-pago configurado com valores fictícios e um cliente de teste cuja avaliação já tenha encerrado. No ambiente local, configure `ASAAS_ENV=sandbox`, `ASAAS_API_BASE_URL_SANDBOX=https://api-sandbox.asaas.com/v3`, uma chave Sandbox em `ASAAS_API_KEY` e `PRE_PAGO_CONTRATACAO_HABILITADA=true`.

Gere o Pix no Financeiro, confirme o pagamento simulado no painel Asaas Sandbox e clique em **Verificar pagamento** no Financeiro. Essa ação consulta a cobrança diretamente no Asaas, verifica seus dados e processa a ativação e a recarga inicial, quando houver. Repita com outro cliente sem incluir recarga.

A consulta funciona em localhost. A entrega automática do webhook pelo Asaas requer uma URL HTTPS acessível ao provedor e pode ser homologada separadamente.
