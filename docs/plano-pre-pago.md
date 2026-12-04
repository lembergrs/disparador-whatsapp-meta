# Plano pré-pago — especificação de implementação

## Regras aprovadas
- Modalidade independente da recorrência; taxa única de ativação, sem mensalidade ou fidelidade.
- Um número e duas vagas de usuário inicialmente; parâmetros comerciais configuráveis.
- Recarga inicial opcional, podendo integrar o mesmo Pix da ativação com composição discriminada.
- Apenas Pix para ativação, recargas e vagas adicionais. Não alterar meios de pagamento dos planos recorrentes.
- Créditos adquiridos acumulativos, sem expiração enquanto cadastro ativo. Sem saldo negativo para novos envios.
- Trial atual preservado (7 dias ou 200 mensagens); pré-pago disponível na escolha posterior.
- Vagas adicionais adquiridas por pagamento único, reutilizáveis. Reembolso somente até sete dias do pagamento e se nunca ocupadas, ressalvados direitos legais. Registrar primeira ocupação permanentemente, inclusive reativação.
- Cobrar tentativa efetiva originada pelo sistema (disparo, campanha, central de conversas), inclusive falha Meta. Não cobrar mensagens externas App/Web, sincronização, recebimento ou confirmação de status. Retentativa automática da mesma operação não duplica débito.
- Cancelamento: bloquear novos envios, resolver operações em trânsito, liberar reservas não utilizadas, apurar saldo adquirido e devolver mediante aprovação administrativa. Preservar histórico.
- Migração para Básico/Profissional: saldo remanescente abate mensalidades sucessivas até zerar; cobrança externa apenas da diferença.
- NFS-e por pagamento mediante solicitação, observadas obrigações fiscais; discriminação sugerida pela composição e editável pelo administrador antes da emissão. Persistir texto efetivo e impedir duplicidade.
- Publicação somente após homologação; não habilitar contratação durante desenvolvimento.

## Arquitetura e invariantes
Carteira em centavos inteiros, com saldo disponível e reservado, ledger imutável, lotes de origem por pagamento e alocação FIFO. Todas as movimentações atômicas na mesma conexão/transação InnoDB, com bloqueio por cliente e chaves de idempotência únicas. Não confundir saldo pré-pago com consumo mensal ou descontos. Reservar custo total de campanhas; congelar preço por operação; liberar apenas reservas não consumidas. Tratar resultado externo ambíguo sem reenvio cego: banco e API Meta não compartilham transação. Registrar estados de tentativa e reconciliar interrupções. Webhook de entrega não estorna créditos.

Cobrança Pix confirmada deve ser validada por identidade, valor e finalidade; eventos repetidos não duplicam crédito. Recarga pendente/vencida não suspende acesso. Reversões financeiras devem bloquear novas operações quando necessário e preservar trilha de auditoria. Reembolso reserva saldo antes de solicitar devolução externa e baixa somente após confirmação; conciliar falhas e resultados ambíguos. Migração deve impedir uso simultâneo da carteira em disparos e mensalidades.

## Etapas
1. Inspecionar migrations e convenções de testes; adicionar esquema compatível, parâmetros e serviço de carteira isolado.
2. Integrar ativação, composição e recarga Pix com FinanceiroWorkflowService e AsaasService; excluir recorrência e inadimplência por recarga.
3. Centralizar limite efetivo e ocupação de vagas adicionais.
4. Auditar todos os caminhos de envio (DisparoController, CampanhaController, WorkerService, ConversaController, Partner API, MetaService e webhooks); integrar autorização, reservas e débitos.
5. Cancelamento, reembolsos e migração com abatimento.
6. Interfaces, contratação, extrato e NFS-e (NfseController, NfseEmissionService, persistência e view).
7. Homologação e regressão antes de publicação.

## Pendências de implementação
Valores comerciais definitivos, tratamento fiscal de recargas e abatimentos, política de descontos promocionais na migração, tratamento de reações e demais operações não textuais. Validar origem de eventos de coexistência no código e em testes reais. Nenhuma mudança de produção autorizada por esta especificação.
