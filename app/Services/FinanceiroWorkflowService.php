<?php

namespace Services;

use Models\Assinatura;
use Models\Cliente;
use Models\Cobranca;
use Models\FinanceiroTransacao;
use Models\MetaConta;
use Models\Plano;
use Models\PagamentoPrePago;
use Models\ParceiroFinanceiro;
use Services\Indicacao\IndicacaoDescontoService;
use Services\Indicacao\IndicacaoAuditoriaService;
use Services\Indicacao\IndicacaoPrimeiroPagamentoService;

class FinanceiroWorkflowService
{
    private $clientes;
    private $assinaturas;
    private $cobrancas;
    private $planos;
    private $asaas;
    private $recorrencia;
    private $transacao;
    private $metas;
    private $descontosIndicacao;
    private $auditoriaIndicacao;
    private $primeiroPagamentoIndicacao;
    private $descontoBoasVindas;
    private $notificacoesFinanceiras;
    private $parceiroFinanceiro;

    public function __construct($clientes = null, $assinaturas = null, $cobrancas = null, $planos = null, $asaas = null, $recorrencia = null, $transacao = null, $metas = null, $descontosIndicacao = null, $auditoriaIndicacao = null, $primeiroPagamentoIndicacao = null, $descontoBoasVindas = null, $notificacoesFinanceiras = null)
    {
        $this->clientes = $clientes ?: new Cliente();
        $this->assinaturas = $assinaturas ?: new Assinatura();
        $this->cobrancas = $cobrancas ?: new Cobranca();
        $this->planos = $planos ?: new Plano();
        $this->asaas = $asaas ?: new AsaasService();
        $this->recorrencia = $recorrencia ?: new FinanceiroRecorrenciaService();
        $this->transacao = $transacao ?: new FinanceiroTransacao();
        $this->metas = $metas ?: new MetaConta();
        $this->descontosIndicacao = $descontosIndicacao;
        $this->auditoriaIndicacao = $auditoriaIndicacao;
        $this->primeiroPagamentoIndicacao = $primeiroPagamentoIndicacao;
        $this->descontoBoasVindas = $descontoBoasVindas ?: new DescontoBoasVindasService($this->cobrancas);
        $this->notificacoesFinanceiras = $notificacoesFinanceiras;
        $this->parceiroFinanceiro = new ParceiroFinanceiro();
    }

    public function contratarPlano(int $clienteId, int $planoId, string $ciclo): array
    {
        $this->validarFluxoContratualRecorrente($clienteId);
        if (PlanoPrePagoConfigService::contratacaoHabilitada()
            && (new PagamentoPrePago())->possuiAtivacaoAberta($clienteId)) {
            throw new \DomainException('Existe um Pix de ativação pré-pago em aberto.');
        }
        if(!Plano::cicloValido($ciclo)){
            throw new \DomainException('Ciclo de cobrança inválido.');
        }
        $plano = $this->planos->buscarPublico($planoId);
        if(!$plano){
            throw new \DomainException('Plano inválido.');
        }
        if(PlanoPrePagoConfigService::ehPrePago($plano)){
            throw new \DomainException('A contratação do pré-pago ainda não está disponível.');
        }
        $limite = $this->metas->validarLimiteNumerosPlano($clienteId, $plano['PLA_LimiteNumeros']);
        if(empty($limite['permitido'])){
            throw new \DomainException($limite['mensagem']);
        }
        $pendente = $this->cobrancas->buscarPendentePorCliente($clienteId);
        if($pendente){
            if((int) $pendente['PLA_ID'] !== $planoId){
                throw new \DomainException('Já existe uma cobrança pendente para este cliente.');
            }
            $integracao = $this->integrarCobrancaAsaas($clienteId, (int) $pendente['COB_ID'], $plano, $ciclo);
            return array_merge($integracao, ['cobranca_id'=>(int) $pendente['COB_ID'], 'plano'=>$plano]);
        }

        $valor = Plano::valorPorCiclo($plano, $ciclo);
        $proxima = date('Y-m-d', strtotime('+' . Plano::mesesPorCiclo($ciclo) . ' months'));
        $cobrancaId = $this->transacao->executar(function() use ($clienteId, $plano, $ciclo, $valor, $proxima){
            if (PlanoPrePagoConfigService::contratacaoHabilitada()) {
                $this->clientes->buscarParaAtualizacao($clienteId);
                if ((new PagamentoPrePago())->possuiAtivacaoAberta($clienteId)) {
                    throw new \DomainException('Existe um Pix de ativação pré-pago em aberto.');
                }
            }
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['plano'=>$plano['PLA_ID'], 'status_pagamento'=>'pendente']);
            $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'pendente', ['ciclo'=>$ciclo, 'valor'=>$valor, 'proxima_cobranca'=>$proxima]);
            $assinatura = $this->assinaturas->buscarParaPagamento($clienteId, $plano['PLA_ID']);
            return $this->cobrancas->criar([
                'cliente'=>$clienteId, 'plano'=>$plano['PLA_ID'], 'assinatura'=>$assinatura['ASS_ID'] ?? null,
                'valor'=>$valor, 'vencimento'=>date('Y-m-d', strtotime('+3 days')), 'vencimento_efetivo'=>date('Y-m-d', strtotime('+3 days')), 'tipo'=>'mensalidade',
                'provider'=>'asaas', 'provider_status'=>'local_pendente'
            ]);
        });

        $integracao = $this->integrarCobrancaAsaas($clienteId, (int) $cobrancaId, $plano, $ciclo);
        $this->log('contratacao', ['cliente_id'=>$clienteId, 'cobranca_id'=>$cobrancaId, 'sucesso'=>$integracao['sucesso']]);
        return array_merge($integracao, ['cobranca_id'=>(int) $cobrancaId, 'plano'=>$plano]);
    }

    private function validarFluxoContratualRecorrente(int $clienteId): void
    {
        $cliente = $this->clientes->buscar($clienteId);
        $planoId = (int) ($cliente['CLI_Plano_DR'] ?? 0);
        if ($planoId > 0 && PlanoPrePagoConfigService::ehPrePago($this->planos->buscar($planoId) ?: [])) {
            throw new \DomainException('Este contrato precisa do fluxo específico de cancelamento ou migração do pré-pago.');
        }
    }

    /**
     * Fluxo interno de homologação. A contratação pública permanece desabilitada.
     */
    public function criarCobrancaPrePago(int $clienteId, int $planoId, string $tipo, string $chave, int $recargaCentavos = 0, int $quantidadeVagas = 1): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $chave)) {
            throw new \DomainException('Chave inválida para cobrança pré-paga.');
        }

        $pagamentos = new PagamentoPrePago();
        $cobrancaId = $this->transacao->executar(function () use ($pagamentos, $clienteId, $planoId, $tipo, $chave, $recargaCentavos, $quantidadeVagas) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            $plano = $this->planos->buscar($planoId);
            if (!$cliente || !$plano || ($plano['PLA_Ativo'] ?? '') !== 'S' || !PlanoPrePagoConfigService::ehPrePago($plano)) {
                throw new \DomainException('Cliente ou plano pré-pago inválido.');
            }

            $existente = $pagamentos->buscarPorChave($clienteId, $chave);
            if ($existente) {
                $composicao = ComposicaoPagamentoPrePago::persistida($existente);
                $tipoOriginal = $composicao['ativacao_centavos'] > 0 ? 'ativacao'
                    : ($composicao['vaga_centavos'] > 0 ? 'vaga' : 'recarga');
                if ((int) $existente['PLA_ID'] !== $planoId || $tipoOriginal !== $tipo
                    || $composicao['recarga_centavos'] !== $recargaCentavos
                    || $composicao['quantidade_vagas'] !== $quantidadeVagas) {
                    throw new \DomainException('A chave já identifica uma cobrança com outros dados.');
                }
                return (int) $existente['COB_ID'];
            }

            $composicao = match ($tipo) {
                'ativacao' => ComposicaoPagamentoPrePago::ativacao($plano, $recargaCentavos),
                'recarga' => ComposicaoPagamentoPrePago::recarga($plano, $recargaCentavos),
                'vaga' => ComposicaoPagamentoPrePago::vagaAdicional($plano, $quantidadeVagas),
                default => throw new \DomainException('Finalidade de cobrança pré-paga inválida.'),
            };
            if ($tipo === 'vaga' && $recargaCentavos !== 0) {
                throw new \DomainException('A vaga adicional deve ser paga em um Pix separado.');
            }
            $this->validarClientePrePago($cliente, $plano, $tipo === 'ativacao');
            if ($tipo === 'ativacao' && $pagamentos->possuiAtivacaoAberta($clienteId)) {
                throw new \DomainException('Já existe um Pix de ativação em aberto.');
            }

            $vencimento = date('Y-m-d', strtotime('+3 days'));
            $id = (int) $this->cobrancas->criar([
                'cliente' => $clienteId,
                'plano' => $planoId,
                'valor' => ComposicaoPagamentoPrePago::valorDecimal($composicao['total_centavos']),
                'forma' => 'pix',
                'tipo' => PagamentoPrePago::ORIGEM,
                'vencimento' => $vencimento,
                'vencimento_efetivo' => $vencimento,
                'origem' => PagamentoPrePago::ORIGEM,
                'provider' => 'asaas',
                'provider_status' => 'local_pendente',
            ]);
            $pagamentos->registrar($id, $clienteId, $planoId, $chave, $composicao);
            return $id;
        });

        return array_merge($this->integrarPixPrePago($clienteId, $cobrancaId, $pagamentos), ['cobranca_id' => $cobrancaId]);
    }

    private function validarClientePrePago(array $cliente, array $plano, bool $ativacao): void
    {
        $clienteId = (int) $cliente['CLI_ID'];
        $jaAtivo = (int) $cliente['CLI_Plano_DR'] === (int) $plano['PLA_ID']
            && ($cliente['CLI_StatusPagamento'] ?? '') === 'pago'
            && ($cliente['CLI_StatusCadastro'] ?? '') === 'ativo';

        if (!$ativacao) {
            if (!$jaAtivo || ($cliente['CLI_Ativo'] ?? '') !== 'S') {
                throw new \DomainException('O cliente precisa ter pré-pago ativo.');
            }
            return;
        }

        if ($jaAtivo || $this->assinaturas->buscarAtualPorCliente($clienteId)) {
            throw new \DomainException('O cliente já possui um contrato em aberto.');
        }
        $limite = $this->metas->validarLimiteNumerosPlano($clienteId, $plano['PLA_LimiteNumeros']);
        if (empty($limite['permitido'])) {
            throw new \DomainException($limite['mensagem']);
        }
    }

    private function integrarPixPrePago(int $clienteId, int $cobrancaId, PagamentoPrePago $pagamentos): array
    {
        return $this->cobrancas->comLockIntegracao($cobrancaId, function () use ($clienteId, $cobrancaId, $pagamentos) {
            $cobranca = $this->cobrancas->buscar($cobrancaId);
            $cliente = $this->clientes->buscar($clienteId);
            $composicao = ComposicaoPagamentoPrePago::persistida($pagamentos->buscar($cobrancaId));
            $referencia = 'pre_pago_' . $cobrancaId;

            if (($cobranca['COB_Origem'] ?? '') !== PagamentoPrePago::ORIGEM || (int) $cobranca['CLI_ID'] !== $clienteId) {
                throw new \DomainException('Cobrança pré-paga inválida.');
            }
            if ($cobranca['COB_Status'] === 'pago') {
                return ['sucesso' => true, 'status' => 'pago'];
            }
            if ($cobranca['COB_Status'] === 'cancelado') {
                throw new \DomainException('O Pix pré-pago foi cancelado.');
            }

            $customerId = trim((string) ($cobranca['COB_ProviderCustomerId'] ?? $cliente['CLI_ProviderCustomerId'] ?? ''));
            if ($customerId === '') {
                $resposta = $this->asaas->criarOuAtualizarCliente($cliente);
                $customerId = (string) ($resposta['response']['id'] ?? '');
                if (empty($resposta['sucesso']) || $customerId === '') {
                    return ['sucesso' => false, 'mensagem' => 'Não foi possível cadastrar o cliente no Asaas.'];
                }
                $this->clientes->atualizarProviderPagamento($clienteId, 'asaas', $customerId);
            }

            $idExterno = (string) ($cobranca['COB_ProviderPaymentId'] ?? '');
            $consulta = $idExterno === ''
                ? $this->asaas->buscarCobrancaPorReferenciaExterna($referencia)
                : $this->asaas->consultarCobranca($idExterno);
            if (empty($consulta['sucesso'])) {
                return ['sucesso' => false, 'mensagem' => 'Não foi possível consultar o Pix no Asaas.'];
            }
            $encontradas = $idExterno === '' ? ($consulta['response']['data'] ?? []) : [$consulta['response']];
            if (count($encontradas) > 1) {
                throw new \DomainException('O Pix possui mais de uma cobrança externa e precisa ser conciliado.');
            }
            $payment = reset($encontradas);
            if (!$payment) {
                if ($cobranca['COB_ProviderStatus'] !== 'local_pendente' || $cobranca['COB_Status'] !== 'pendente') {
                    return ['sucesso' => false, 'mensagem' => 'A criação do Pix aguarda conciliação com o Asaas.'];
                }
                if (!$this->cobrancas->atualizarIntegracaoProvider($cobrancaId, [
                    'provider_customer_id' => $customerId, 'provider_status' => 'pre_pago_criacao_iniciada'
                ])) {
                    throw new \RuntimeException('Não foi possível registrar a tentativa de criação do Pix.');
                }
                $resposta = $this->asaas->criarPixPrePago($customerId, $cobranca['COB_DataVencimento'], $referencia, $composicao);
                if (empty($resposta['sucesso'])) {
                    return ['sucesso' => false, 'mensagem' => 'A criação do Pix aguarda conciliação com o Asaas.'];
                }
                $payment = $resposta['response'];
            }

            ComposicaoPagamentoPrePago::conferirPix($payment, $customerId, $referencia, $composicao['total_centavos']);
            $paymentId = (string) ($payment['id'] ?? '');
            if ($paymentId === '' || ($idExterno !== '' && $paymentId !== $idExterno)) {
                throw new \DomainException('Identificador do Pix divergente.');
            }
            if (!$this->cobrancas->atualizarIntegracaoProvider($cobrancaId, [
                'provider_customer_id' => $customerId,
                'provider_payment_id' => $paymentId,
                'link_pagamento' => $payment['invoiceUrl'] ?? null,
            ])) {
                throw new \RuntimeException('Não foi possível vincular o Pix à cobrança.');
            }

            $status = (string) ($payment['status'] ?? '');
            if (in_array($status, ['RECEIVED', 'CONFIRMED'], true)) {
                return $this->processarPagamentoWebhook(['event' => 'PAYMENT_' . $status, 'payment' => $payment])
                    + ['sucesso' => true, 'mensagem' => 'Pagamento confirmado pelo Asaas.'];
            }

            $pix = $this->asaas->buscarPixQrCode($paymentId);
            $dados = !empty($pix['sucesso']) ? ($pix['response'] ?? []) : [];
            $this->cobrancas->atualizarIntegracaoProvider($cobrancaId, [
                'pix_copia_cola' => $dados['payload'] ?? null, 'qr_code' => $dados['encodedImage'] ?? null,
            ]);
            return ['sucesso' => !empty($dados['payload']) || $this->linkPagamentoValido($payment['invoiceUrl'] ?? null)];
        });
    }

    public function ofertasParaContratacao(int $clienteId, array $planos, ?array $cobrancaPendente = null): array
    {
        $ofertas = [];
        $cobrancaPendenteId = !empty($cobrancaPendente['COB_ID']) ? (int) $cobrancaPendente['COB_ID'] : null;
        $elegivel = $this->descontoBoasVindas->clienteElegivel($clienteId, $cobrancaPendenteId);

        foreach($planos as $plano){
            if(PlanoPrePagoConfigService::ehPrePago($plano)){ continue; }
            $planoId = (int) ($plano['PLA_ID'] ?? 0);
            foreach(array_keys(Plano::CICLOS) as $ciclo){
                $ofertaBoasVindas = $this->descontoBoasVindas->calcular($plano, $ciclo);
                $valorBaseCentavos = $ofertaBoasVindas['valor_base_centavos'];
                $descontoInicialCentavos = 0;
                $cobrancaPendenteCorresponde = !empty($cobrancaPendente)
                    && (int) ($cobrancaPendente['PLA_ID'] ?? 0) === $planoId
                    && (string) ($cobrancaPendente['COB_Ciclo'] ?? '') === $ciclo;

                if($elegivel && (empty($cobrancaPendente) || $cobrancaPendenteCorresponde)){
                    $descontoInicialCentavos = $ofertaBoasVindas['desconto_centavos'];
                }

                if($cobrancaPendenteCorresponde && array_key_exists('COB_DescontoInicialCentavos', $cobrancaPendente)){
                    if(isset($cobrancaPendente['COB_ValorBaseCentavos'])){
                        $valorBaseCentavos = max(0, (int) $cobrancaPendente['COB_ValorBaseCentavos']);
                    }
                    $descontoInicialCentavos = max(0, (int) ($cobrancaPendente['COB_DescontoInicialCentavos'] ?? 0));
                }

                $ofertas[$planoId][$ciclo] = [
                    'elegivel'=>$descontoInicialCentavos > 0,
                    'valor_normal_centavos'=>$valorBaseCentavos,
                    'desconto_inicial_centavos'=>$descontoInicialCentavos,
                    'primeiro_pagamento_centavos'=>max(0, $valorBaseCentavos - $descontoInicialCentavos)
                ];
            }
        }

        return $ofertas;
    }

    public function confirmarPagamentoManual(int $cobrancaId, array $dados = []): array
    {
        $cobranca = $this->cobrancas->buscar($cobrancaId);
        if(!$cobranca || !in_array(strtolower((string) $cobranca['COB_Status']), ['pendente','vencido'], true)){
            throw new \DomainException('Não foi possível lançar o pagamento.');
        }
        if (($cobranca['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
            throw new \DomainException('O pagamento pré-pago deve ser confirmado pelo Asaas.');
        }
        $situacaoAnterior = $this->servicoNotificacoesFinanceiras()->situacaoAntesPagamento((int)$cobranca['CLI_ID']);
        $valorPagoCentavos = $this->valorManualEmCentavos($dados['valor_pago'] ?? null);
        $temDescontoIndicacao = (int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0) > 0;
        $decisaoIndicacao = trim((string) ($dados['decisao_indicacao'] ?? ''));
        if($temDescontoIndicacao && !in_array($decisaoIndicacao, ['aplicado', 'nao_aplicado'], true)){
            throw new \DomainException('Informe se o desconto de indicação foi aplicado.');
        }
        if(!$temDescontoIndicacao){ $decisaoIndicacao = null; }

        $composicao = $this->composicaoCobranca($cobranca);
        $valorEsperadoCentavos = $decisaoIndicacao === 'nao_aplicado'
            ? $composicao['sem_indicacao_centavos']
            : $composicao['com_indicacao_centavos'];
        $divergente = $valorPagoCentavos !== $valorEsperadoCentavos;
        if($divergente && empty($dados['confirmar_valor_divergente'])){
            throw new \DomainException('Confirme que o valor informado diverge do valor esperado antes de lançar o pagamento.');
        }
        $motivo = trim((string) ($dados['motivo'] ?? ''));
        if(mb_strlen($motivo, 'UTF-8') > 500){ throw new \DomainException('A observação deve ter no máximo 500 caracteres.'); }
        $usuarioId = (int) ($dados['usuario_id'] ?? 0) ?: null;

        $this->transacao->executar(function() use ($cobrancaId, $cobranca, $valorPagoCentavos, $decisaoIndicacao, $motivo, $usuarioId, $divergente, $valorEsperadoCentavos, $situacaoAnterior){
            $atualizada = $this->cobrancas->buscarParaAtualizacao($cobrancaId);
            if(!$atualizada || !in_array(strtolower((string) $atualizada['COB_Status']), ['pendente','vencido'], true)){
                throw new \DomainException('Não foi possível lançar o pagamento.');
            }
            if($decisaoIndicacao === 'aplicado'){
                $this->servicoDescontosIndicacao()->confirmarUtilizacao('cobranca', (string) $cobrancaId);
            }elseif($decisaoIndicacao === 'nao_aplicado'){
                $this->liberarDescontoIndicacao($atualizada, $motivo !== '' ? $motivo : 'pagamento_manual_sem_desconto_indicacao');
            }
            if(!$this->cobrancas->registrarPagamentoManual($cobrancaId, [
                'valor_pago_centavos'=>$valorPagoCentavos,
                'decisao_indicacao'=>$decisaoIndicacao,
                'motivo'=>$motivo,
                'usuario_id'=>$usuarioId,
                'valor_esperado_centavos'=>$valorEsperadoCentavos,
                'valor_divergente'=>$divergente
            ])){
                throw new \RuntimeException('Não foi possível registrar a auditoria do pagamento manual.');
            }
            if($decisaoIndicacao !== null && class_exists(IndicacaoAuditoriaService::class)){
                $this->servicoAuditoriaIndicacao()->registrar('cobranca', $cobrancaId, 'pagamento_manual_confirmado', null, 'pago', $motivo ?: null, $usuarioId, 'manual:' . $cobrancaId, [
                    'origem'=>'manual', 'valor_pago_centavos'=>$valorPagoCentavos, 'valor_esperado_centavos'=>$valorEsperadoCentavos,
                    'decisao_indicacao'=>$decisaoIndicacao, 'valor_divergente'=>$divergente ? 'sim' : 'nao'
                ]);
            }
            if(!$this->cobrancas->marcarPago($cobrancaId)){
                throw new \RuntimeException('Não foi possível lançar o pagamento.');
            }
            $this->aplicarPagamentoDaCobranca($cobranca);
            if(($cobranca['COB_Origem'] ?? '') !== 'partner_api'){
                $this->clientes->atualizarEstadoFinanceiro($cobranca['CLI_ID'], ['status_pagamento'=>'pago', 'status_cadastro'=>'ativo', 'liberar_se_vazio'=>true]);
                $this->processarIndicacaoNoPrimeiroPagamento($cobranca, new \DateTimeImmutable('now'));
            }
            $this->servicoNotificacoesFinanceiras()->agendarPagamentoConfirmado($cobrancaId, $situacaoAnterior);
        });
        $this->log('pagamento_manual', ['cobranca_id'=>$cobrancaId, 'origem'=>'manual', 'valor_pago_centavos'=>$valorPagoCentavos, 'decisao_indicacao'=>$decisaoIndicacao, 'valor_divergente'=>$divergente, 'usuario_id'=>$usuarioId]);
        return ['sucesso'=>true, 'cobranca'=>$cobranca];
    }

    public function processarPagamentoWebhook(array $payload): array
    {
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
        $paymentId = trim((string) ($payment['id'] ?? ''));
        if($paymentId === ''){ return ['processado'=>false, 'motivo'=>'payment_id_ausente']; }
        $cobranca = $this->cobrancas->buscarPorProviderPaymentId('asaas', $paymentId);
        if(!$cobranca){ return ['processado'=>false, 'motivo'=>'cobranca_nao_encontrada']; }

        $evento = trim((string) ($payload['event'] ?? ''));
        $providerStatus = trim((string) ($payment['status'] ?? ''));
        $eventId = trim((string) ($payload['id'] ?? $payload['eventId'] ?? ''));
        if($eventId === ''){
            $data = trim((string) ($payload['dateCreated'] ?? $payment['dateCreated'] ?? 'sem_data'));
            $eventId = hash('sha256', implode('|', ['asaas',$paymentId,$evento,$providerStatus,$data]));
        }
        $status = $this->statusCobrancaPorEvento($evento);
        $situacaoAnterior = $status === 'pago' && ($cobranca['COB_Origem'] ?? '') !== PagamentoPrePago::ORIGEM ? $this->servicoNotificacoesFinanceiras()->situacaoAntesPagamento((int)$cobranca['CLI_ID']) : 'regular';

        return $this->transacao->executar(function() use ($cobranca, $eventId, $evento, $providerStatus, $payload, $payment, $status, $situacaoAnterior){
            $atualizada = $this->cobrancas->buscarParaAtualizacao($cobranca['COB_ID']);
            if(!$atualizada){ throw new \RuntimeException('Cobrança não encontrada durante o processamento.'); }
            if (($atualizada['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
                return $this->processarWebhookPrePago($atualizada, $payment, $payload, $eventId, $evento, $status);
            }
            if ($status === 'pago' && (int) ($atualizada['COB_CreditoPrePagoCentavos'] ?? 0) > 0) {
                $this->validarPagamentoComAbatimento($atualizada, $payment);
            }
            $transicao = $this->resolverTransicaoWebhook(strtolower((string) $atualizada['COB_Status']), $evento, $status);
            $payloadSeguro = $this->payloadProviderSeguro($payload, $transicao);
            $registro = $this->cobrancas->registrarEventoProvider($cobranca['COB_ID'], 'asaas', $eventId, $evento, $providerStatus, $payloadSeguro);
            if($registro === 'duplicado'){
                return ['processado'=>false, 'duplicado'=>true];
            }
            if(!$transicao['aplicar']){
                return ['processado'=>true, 'ignorado'=>true, 'motivo'=>$transicao['motivo'], 'status'=>$transicao['atual']];
            }
            $status = $transicao['novo'];
            $dados = ['provider_status'=>$providerStatus, 'provider_payload'=>$payloadSeguro];
            if($status !== null){ $dados['status'] = $status; }
            if($status === 'pago'){ $dados['data_pagamento'] = date('Y-m-d H:i:s'); }
            $this->cobrancas->atualizarIntegracaoProvider($cobranca['COB_ID'], $dados);

            if($status === 'pago'){
                $this->reconciliarDescontoIndicacaoNoPagamento($atualizada, $payment);
                $this->aplicarPagamentoDaCobranca($cobranca);
                if(($cobranca['COB_Origem'] ?? '') !== 'partner_api'){
                    $this->clientes->atualizarEstadoFinanceiro($cobranca['CLI_ID'], ['status_pagamento'=>'pago','status_cadastro'=>'ativo','ativo'=>'S']);
                    $this->processarIndicacaoNoPrimeiroPagamento($cobranca, new \DateTimeImmutable('now'));
                }
                $this->servicoNotificacoesFinanceiras()->agendarPagamentoConfirmado((int)$cobranca['COB_ID'], $situacaoAnterior);
            }elseif($status === 'vencido'){
                $this->parceiroFinanceiro->marcarStatusCobrancaPartner($cobranca, 'vencido');
                if(($cobranca['COB_Origem'] ?? '') !== 'partner_api'){ $this->clientes->atualizarEstadoFinanceiro($cobranca['CLI_ID'], ['status_pagamento'=>'pendente']); }
            }elseif($status === 'cancelado' && strtolower((string) $atualizada['COB_Status']) !== 'pago'){
                $this->parceiroFinanceiro->marcarStatusCobrancaPartner($cobranca, 'cancelado');
                $this->liberarDescontoIndicacao($atualizada, 'cobranca_cancelada_provider');
                if(($cobranca['COB_Origem'] ?? '') !== 'partner_api'){ $this->clientes->atualizarEstadoFinanceiro($cobranca['CLI_ID'], ['status_pagamento'=>'pendente']); }
            }elseif($evento === 'PAYMENT_REFUNDED'){
                // Reembolso afeta a cobrança e a situação financeira, mas a decisão
                // contratual permanece separada e não cancela assinaturas em massa.
                if(($cobranca['COB_Origem'] ?? '') !== 'partner_api'){ $this->clientes->atualizarEstadoFinanceiro($cobranca['CLI_ID'], ['status_pagamento'=>'pendente']); }
            }
            $this->log('webhook_asaas', ['cobranca_id'=>$cobranca['COB_ID'], 'evento'=>$evento, 'status'=>$status]);
            return ['processado'=>true, 'status'=>$status];
        });
    }

    private function processarWebhookPrePago(array $cobranca, array $payment, array $payload, string $eventId, string $evento, ?string $status): array
    {
        $id = (int) $cobranca['COB_ID'];
        $clienteId = (int) $cobranca['CLI_ID'];
        $pagamentos = new PagamentoPrePago();
        $registro = $pagamentos->buscar($id);
        if (!$registro || (int) $registro['CLI_ID'] !== $clienteId || (int) $registro['PLA_ID'] !== (int) $cobranca['PLA_ID']) {
            throw new \DomainException('Composição da cobrança pré-paga ausente ou divergente.');
        }
        $composicao = ComposicaoPagamentoPrePago::persistida($registro);
        ComposicaoPagamentoPrePago::conferirPix($payment, (string) $cobranca['COB_ProviderCustomerId'], 'pre_pago_' . $id, $composicao['total_centavos']);
        if ($this->valorProviderEmCentavos($cobranca['COB_Valor']) !== $composicao['total_centavos']) {
            throw new \DomainException('Valor da cobrança local diverge da composição pré-paga.');
        }
        $providerStatus = (string) ($payment['status'] ?? '');
        if ($status === 'pago' && !in_array($providerStatus, ['RECEIVED', 'CONFIRMED'], true)) {
            throw new \DomainException('O Pix pré-pago não consta como confirmado.');
        }
        if ($evento === 'PAYMENT_REFUNDED') {
            throw new \DomainException('O reembolso pré-pago precisa de conciliação financeira.');
        }

        $transicao = $this->resolverTransicaoWebhook($cobranca['COB_Status'], $evento, $status);
        $payloadSeguro = $this->payloadProviderSeguro($payload, $transicao);
        $eventoGravado = $this->cobrancas->registrarEventoProvider($id, 'asaas', $eventId, $evento, $providerStatus, $payloadSeguro);
        if ($eventoGravado === false) {
            throw new \RuntimeException('Não foi possível registrar o evento do Pix.');
        }
        if ($eventoGravado === 'duplicado' || !$transicao['aplicar']) {
            return ['processado' => true, 'ignorado' => true, 'status' => $cobranca['COB_Status']];
        }

        $dados = ['status' => $status, 'provider_status' => $providerStatus, 'provider_payload' => $payloadSeguro];
        if ($status === 'pago') {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            $plano = $this->planos->buscar((int) $cobranca['PLA_ID']);
            if (!$cliente || !$plano || !PlanoPrePagoConfigService::ehPrePago($plano)) {
                throw new \DomainException('Cliente ou plano pré-pago indisponível.');
            }

            $ativacao = $composicao['ativacao_centavos'] > 0;
            $cancelamento = ($cliente['CLI_StatusCadastro'] ?? '') === 'suspenso'
                ? (new CancelamentoPrePagoService())->buscar($clienteId)
                : null;
            $pixEmConciliacao = !$ativacao && $cancelamento && $cancelamento['PPC_ApuradoEm'] === null
                && (int) $cliente['CLI_Plano_DR'] === (int) $plano['PLA_ID']
                && ($cliente['CLI_StatusPagamento'] ?? '') === 'pago';
            if (!$pixEmConciliacao) {
                $this->validarClientePrePago($cliente, $plano, $ativacao);
            }
            $pagoEm = date('Y-m-d H:i:s');
            $dados['data_pagamento'] = $pagoEm;
            if ($composicao['recarga_centavos'] > 0) {
                (new CreditosPrePagoService())->creditarPagamentoConfirmado($clienteId, $id, $composicao['recarga_centavos'], $pagoEm);
            }
            if ($composicao['vaga_centavos'] > 0) {
                $pagamentos->concederVagas($id, $clienteId, $pagoEm, $composicao['quantidade_vagas']);
            }
            if ($ativacao && !$this->clientes->atualizarEstadoFinanceiro($clienteId, [
                'plano' => (int) $cobranca['PLA_ID'], 'status_pagamento' => 'pago',
                'status_cadastro' => 'ativo', 'ativo' => 'S', 'liberar_se_vazio' => true,
            ])) {
                throw new \RuntimeException('Não foi possível ativar o pré-pago.');
            }
        }

        if (!$this->cobrancas->atualizarIntegracaoProvider($id, $dados)) {
            throw new \RuntimeException('Não foi possível atualizar a cobrança pré-paga.');
        }
        return ['processado' => true, 'status' => $status];
    }

    public function gerarCobrancasRecorrentes(): array
    {
        $resultado = ['assinaturas_processadas'=>0,'cobrancas_geradas'=>0,'cobrancas_ignoradas_duplicidade'=>0,'erros'=>0];
        foreach($this->assinaturas->listarParaRecorrencia($this->recorrencia->diasAntecedencia()) as $assinatura){
            $resultado['assinaturas_processadas']++;
            $vencimento = $assinatura['ASS_DataProximaCobranca'] ?: date('Y-m-d');
            $existente = $this->cobrancas->buscarPorCompetencia($assinatura['ASS_ID'], $vencimento, 'mensalidade');
            if($existente && $existente['COB_Status'] !== 'cancelado' && !empty($existente['COB_ProviderPaymentId'])){
                $this->reconciliarProximaCobranca($assinatura, $vencimento);
                $resultado['cobrancas_ignoradas_duplicidade']++;
                continue;
            }
            try{
                $reserva = $existente
                    ? ['id'=>(int) $existente['COB_ID'], 'criada'=>false]
                    : $this->transacao->executar(function() use ($assinatura, $vencimento){
                    return $this->cobrancas->criarRecorrenteIdempotente([
                        'cliente'=>$assinatura['CLI_ID'], 'plano'=>$assinatura['PLA_ID'], 'assinatura'=>$assinatura['ASS_ID'],
                        'valor'=>$assinatura['ASS_Valor'], 'vencimento'=>$vencimento, 'vencimento_efetivo'=>$vencimento, 'tipo'=>'mensalidade',
                        'provider'=>'asaas', 'provider_status'=>'local_pendente'
                    ]);
                });
                $cobrancaId = $reserva['id'];
                $plano = $this->planos->buscar($assinatura['PLA_ID']);
                $integracao = $this->integrarCobrancaAsaas($assinatura['CLI_ID'], (int) $cobrancaId, $plano ?: [], $assinatura['ASS_Ciclo']);
                if(!$integracao['sucesso']){
                    $resultado['erros']++;
                    continue;
                }
                $this->reconciliarProximaCobranca($assinatura, $vencimento);
                $resultado['cobrancas_geradas']++;
                $this->log('recorrencia', ['assinatura_id'=>$assinatura['ASS_ID'], 'cobranca_id'=>$cobrancaId, 'integrada'=>$integracao['sucesso']]);
            }catch(\Throwable $e){
                $resultado['erros']++;
                $this->log('erro_recorrencia', ['assinatura_id'=>$assinatura['ASS_ID'], 'erro'=>$e->getMessage()]);
            }
        }
        return $resultado;
    }

    public function processarVencimentos(): array
    {
        $resultado = ['cobrancas_vencidas'=>0,'assinaturas_vencidas'=>0,'clientes_atualizados'=>0,'dias_tolerancia'=>$this->recorrencia->diasTolerancia()];
        $clientes = [];
        foreach($this->cobrancas->listarPendentesVencidas() as $cobranca){
            $this->transacao->executar(function() use ($cobranca, &$resultado, &$clientes){
                if (($cobranca['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
                    $atual = $this->cobrancas->buscarParaAtualizacao($cobranca['COB_ID']);
                    if (($atual['COB_Status'] ?? '') !== 'pendente') {
                        return;
                    }
                }
                $this->cobrancas->atualizarIntegracaoProvider($cobranca['COB_ID'], ['status'=>'vencido']);
                $resultado['cobrancas_vencidas']++;
                if (($cobranca['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
                    return;
                }
                $clienteId = (int) $cobranca['CLI_ID'];
                if(($cobranca['COB_Origem'] ?? '') === 'partner_api'){
                    $this->parceiroFinanceiro->marcarStatusCobrancaPartner($cobranca, 'vencido');
                    return;
                }
                if(!isset($clientes[$clienteId])){
                    $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_pagamento'=>'pendente']);
                    $clientes[$clienteId] = true;
                    $resultado['clientes_atualizados']++;
                }
            });
        }
        $this->log('vencimentos', $resultado);
        return $resultado;
    }

    public function cancelarContrato(int $clienteId, string $motivo = ''): array
    {
        $this->validarFluxoContratualRecorrente($clienteId);
        $this->transacao->executar(function() use ($clienteId){
            foreach($this->cobrancas->listarPendentesPorCliente($clienteId) as $cobranca){
                $this->liberarDescontoIndicacao($cobranca, 'contrato_cancelado');
            }
            $this->assinaturas->cancelarVigentesPorCliente($clienteId);
            $this->cobrancas->cancelarPendentesPorCliente($clienteId);
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_pagamento'=>'pendente', 'status_cadastro'=>'suspenso']);
        });
        $this->log('cancelamento_contrato', ['cliente_id'=>$clienteId, 'motivo'=>$motivo]);
        return ['sucesso'=>true];
    }

    public function cancelarCobranca(int $cobrancaId, string $motivo = 'cancelamento_manual'): array
    {
        $this->transacao->executar(function() use ($cobrancaId, $motivo){
            $cobranca = $this->cobrancas->buscarParaAtualizacao($cobrancaId);
            if(!$cobranca){ throw new \DomainException('Cobrança não encontrada.'); }
            if (($cobranca['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
                throw new \DomainException('O Pix pré-pago exige conciliação com o Asaas para cancelamento.');
            }
            if(($cobranca['COB_Status'] ?? '') === 'cancelado'){ return; }
            if(($cobranca['COB_Status'] ?? '') === 'pago'){ throw new \DomainException('Cobrança paga não pode ser cancelada por este fluxo.'); }
            $this->liberarDescontoIndicacao($cobranca, $motivo);
            $this->cobrancas->cancelar($cobrancaId);
        });
        $this->log('cancelamento_cobranca', ['cobranca_id'=>$cobrancaId, 'motivo'=>$motivo]);
        return ['sucesso'=>true];
    }

    public function migrarClientePrePago(int $clienteId, int $planoId): array
    {
        $plano = $this->planos->buscarPublico($planoId);
        if (!$plano || !Plano::aceitaMigracaoPrePago($plano)) {
            throw new \DomainException('A migração pré-paga está disponível para Básico e Profissional.');
        }
        $ciclo = 'mensal';
        $valor = Plano::valorPorCiclo($plano, $ciclo);

        (new CreditosPrePagoService())->validarEstruturaMigracao();

        $id = $this->transacao->executar(function () use ($clienteId, $plano, $planoId, $ciclo, $valor) {
            $cliente = $this->clientes->buscarParaAtualizacao($clienteId);
            $atual = $this->planos->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0));
            if (!$cliente || !$atual || !PlanoPrePagoConfigService::ehPrePago($atual)
                || ($cliente['CLI_StatusCadastro'] ?? '') !== 'ativo'
                || ($cliente['CLI_StatusPagamento'] ?? '') !== 'pago'
                || $this->assinaturas->buscarAtualPorCliente($clienteId)) {
                throw new \DomainException('O cliente não possui um contrato pré-pago ativo para migrar.');
            }
            $limite = $this->metas->validarLimiteNumerosPlano($clienteId, $plano['PLA_LimiteNumeros']);
            if (empty($limite['permitido'])) {
                throw new \DomainException($limite['mensagem']);
            }

            if ($this->cobrancas->possuiPixPrePagoAberto($clienteId)) {
                throw new \DomainException('Concilie as cobranças Pix pré-pagas antes de migrar.');
            }
            if ((new \Models\DisparoManual())->possuiFilaAberta($clienteId)) {
                throw new \DomainException('Aguarde a fila de disparos manuais antes de migrar.');
            }
            (new \Models\Campanha())->cancelarAbertasPorCliente($clienteId);

            // O bloqueio do cliente impede uma tentativa nova enquanto os saldos e a modalidade são alterados.
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_cadastro' => 'suspenso']);
            (new EnvioPrePagoService())->encerrarOperacoesDoCliente($clienteId);
            if ((new CreditosPrePagoService())->saldo($clienteId)['reservado'] !== 0) {
                throw new \DomainException('Concilie as reservas da carteira antes de migrar.');
            }

            $proxima = date('Y-m-d', strtotime('+1 month'));
            $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'pendente', [
                'ciclo' => $ciclo, 'valor' => $valor, 'proxima_cobranca' => $proxima,
            ]);
            $assinatura = $this->assinaturas->buscarParaPagamento($clienteId, $planoId);
            if (empty($assinatura['ASS_ID'])) {
                throw new \RuntimeException('Não foi possível vincular a nova assinatura.');
            }

            $this->clientes->atualizarEstadoFinanceiro($clienteId, [
                'plano' => $planoId, 'status_pagamento' => 'pendente', 'abater_saldo_pre_pago' => 'S',
            ]);
            $vencimento = date('Y-m-d', strtotime('+3 days'));

            return (int) $this->cobrancas->criar([
                'cliente' => $clienteId, 'plano' => $planoId, 'assinatura' => $assinatura['ASS_ID'],
                'valor' => $valor, 'vencimento' => $vencimento, 'vencimento_efetivo' => $vencimento,
                'tipo' => 'mensalidade', 'provider' => 'asaas', 'provider_status' => 'local_pendente',
            ]);
        });

        return $this->integrarCobrancaAsaas($clienteId, $id, $plano, $ciclo) + ['cobranca_id' => $id];
    }

    public function alterarPlanoCliente(int $clienteId, int $planoId, string $ciclo): array
    {
        $this->validarFluxoContratualRecorrente($clienteId);
        if(!Plano::cicloValido($ciclo)){ throw new \DomainException('Ciclo de cobrança inválido.'); }
        $plano = $this->planos->buscar($planoId);
        if(!$plano){ throw new \DomainException('Plano inválido.'); }
        if(PlanoPrePagoConfigService::ehPrePago($plano)){
            throw new \DomainException('A alteração para o pré-pago ainda não está disponível.');
        }
        $limite = $this->metas->validarLimiteNumerosPlano($clienteId, $plano['PLA_LimiteNumeros']);
        if(empty($limite['permitido'])){ throw new \DomainException($limite['mensagem']); }
        $valor = Plano::valorPorCiclo($plano, $ciclo);
        $proxima = date('Y-m-d', strtotime('+' . Plano::mesesPorCiclo($ciclo) . ' months'));

        if(($plano['PLA_Publico'] ?? 'S') === 'N' && $valor <= 0){
            $this->transacao->executar(function() use ($clienteId, $plano, $ciclo, $valor, $proxima){
                $this->cobrancas->cancelarPendentesPorCliente($clienteId);
                $this->clientes->atualizarEstadoFinanceiro($clienteId, [
                    'plano'=>$plano['PLA_ID'],
                    'status_pagamento'=>'pago',
                    'status_cadastro'=>'ativo',
                    'ativo'=>'S'
                ]);
                $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'ativa', [
                    'ciclo'=>$ciclo,
                    'valor'=>$valor,
                    'proxima_cobranca'=>$proxima
                ]);
            });

            $this->log('atribuicao_plano_privado_cortesia', [
                'cliente_id'=>$clienteId,
                'plano_id'=>$planoId,
                'ciclo'=>$ciclo
            ]);

            return [
                'sucesso'=>true,
                'plano'=>$plano,
                'aguardando_pagamento'=>false,
                'cortesia'=>true
            ];
        }

        if(($plano['PLA_Publico'] ?? 'S') === 'N'){
            $vencimento = date('Y-m-d', strtotime('+3 days'));
            $cobrancaId = $this->transacao->executar(function() use ($clienteId, $plano, $ciclo, $valor, $proxima, $vencimento){
                $this->cobrancas->cancelarPendentesPorCliente($clienteId);
                $this->clientes->atualizarEstadoFinanceiro($clienteId, ['plano'=>$plano['PLA_ID'], 'status_pagamento'=>'pendente']);
                $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'pendente', ['ciclo'=>$ciclo,'valor'=>$valor,'proxima_cobranca'=>$proxima]);
                $assinatura = $this->assinaturas->buscarParaPagamento($clienteId, $plano['PLA_ID']);

                return $this->cobrancas->criar([
                    'cliente'=>$clienteId,
                    'plano'=>$plano['PLA_ID'],
                    'assinatura'=>$assinatura['ASS_ID'] ?? null,
                    'valor'=>$valor,
                    'vencimento'=>$vencimento,
                    'vencimento_efetivo'=>$vencimento,
                    'tipo'=>'mensalidade',
                    'provider'=>'asaas',
                    'provider_status'=>'local_pendente'
                ]);
            });

            $integracao = $this->integrarCobrancaAsaas($clienteId, (int) $cobrancaId, $plano, $ciclo);
            $this->log('atribuicao_plano_privado', [
                'cliente_id'=>$clienteId,
                'plano_id'=>$planoId,
                'ciclo'=>$ciclo,
                'cobranca_id'=>$cobrancaId,
                'sucesso'=>!empty($integracao['sucesso'])
            ]);

            return array_merge($integracao, ['cobranca_id'=>(int) $cobrancaId, 'plano'=>$plano, 'aguardando_pagamento'=>true]);
        }

        $this->transacao->executar(function() use ($clienteId, $plano, $ciclo, $valor, $proxima){
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['plano'=>$plano['PLA_ID']]);
            $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'ativa', ['ciclo'=>$ciclo,'valor'=>$valor,'proxima_cobranca'=>$proxima]);
        });
        $this->log('alteracao_plano', ['cliente_id'=>$clienteId,'plano_id'=>$planoId,'ciclo'=>$ciclo]);
        return ['sucesso'=>true, 'aguardando_pagamento'=>false];
    }

    public function reativarContrato(int $clienteId): array
    {
        $this->validarFluxoContratualRecorrente($clienteId);
        $assinatura = $this->assinaturas->buscarUltimaPorCliente($clienteId);
        if(!$assinatura){ throw new \DomainException('Cliente não possui assinatura para reativação.'); }
        $plano = $this->planos->buscar($assinatura['PLA_ID']);
        if(!$plano){ throw new \DomainException('Plano da assinatura não está disponível.'); }
        $ciclo = $assinatura['ASS_Ciclo'] ?: $plano['PLA_Periodicidade'];
        $valor = $assinatura['ASS_Valor'] ?: Plano::valorPorCiclo($plano, $ciclo);
        $pendente = $this->cobrancas->buscarPendentePorCliente($clienteId);
        if($pendente && (int) $pendente['PLA_ID'] === (int) $plano['PLA_ID']){
            $this->garantirReativacaoPendente($clienteId, $pendente, $plano, $ciclo, $valor);
            $integracao = $this->integrarCobrancaAsaas($clienteId, (int) $pendente['COB_ID'], $plano, $ciclo);
            return array_merge($integracao, ['cobranca_id'=>(int) $pendente['COB_ID']]);
        }
        $cobrancaId = $this->transacao->executar(function() use ($clienteId, $assinatura, $plano, $ciclo, $valor){
            $this->cobrancas->cancelarPendentesPorCliente($clienteId);
            $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'pendente', ['ciclo'=>$ciclo,'valor'=>$valor,'proxima_cobranca'=>date('Y-m-d', strtotime('+' . Plano::mesesPorCiclo($ciclo) . ' months'))]);
            $atual = $this->assinaturas->buscarParaPagamento($clienteId, $plano['PLA_ID']);
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['ativo'=>'S','status_cadastro'=>'suspenso','status_pagamento'=>'pendente','plano'=>$plano['PLA_ID']]);
            $vencimento = date('Y-m-d', strtotime('+3 days'));
            return $this->cobrancas->criar(['cliente'=>$clienteId,'plano'=>$plano['PLA_ID'],'assinatura'=>$atual['ASS_ID'] ?? null,'valor'=>$valor,'vencimento'=>$vencimento,'vencimento_efetivo'=>$vencimento,'tipo'=>'mensalidade','provider'=>'asaas','provider_status'=>'local_pendente']);
        });
        $integracao = $this->integrarCobrancaAsaas($clienteId, (int) $cobrancaId, $plano, $ciclo);
        $this->log('reativacao_contrato', ['cliente_id'=>$clienteId,'cobranca_id'=>$cobrancaId,'integrada'=>$integracao['sucesso']]);
        return array_merge($integracao, ['cobranca_id'=>(int) $cobrancaId]);
    }

    public function recuperarIntegracaoCobranca(int $clienteId, int $cobrancaId): array
    {
        $cobranca = $this->cobrancas->buscar($cobrancaId);
        if(!$cobranca || (int) ($cobranca['CLI_ID'] ?? 0) !== $clienteId){
            throw new \DomainException('Cobrança não disponível para este cliente.');
        }
        if(!in_array((string) ($cobranca['COB_Status'] ?? ''), ['pendente','vencido'], true)){
            throw new \DomainException('Cobrança não está aberta.');
        }
        if (($cobranca['COB_Origem'] ?? '') === PagamentoPrePago::ORIGEM) {
            return $this->integrarPixPrePago($clienteId, $cobrancaId, new PagamentoPrePago());
        }
        $assinatura = $this->assinaturas->buscarParaRegularizacaoFinanceira($clienteId);
        if(!$assinatura || (int) ($cobranca['ASS_ID'] ?? 0) !== (int) $assinatura['ASS_ID']){
            throw new \DomainException('Cobrança não pertence ao contexto financeiro atual.');
        }
        if ((int) ($cobranca['COB_CreditoPrePagoCentavos'] ?? 0) > 0 && !empty($cobranca['COB_ProviderPaymentId'])) {
            return $this->verificarMensalidadeComAbatimento($cobranca);
        }
        $plano = $this->planos->buscar((int) $cobranca['PLA_ID']);
        if(!$plano){ throw new \DomainException('Plano da cobrança não está disponível.'); }
        $ciclo = (string) ($cobranca['COB_Ciclo'] ?? ($assinatura['ASS_Ciclo'] ?? $plano['PLA_Periodicidade']));
        $resultado = $this->integrarCobrancaAsaas($clienteId, $cobrancaId, $plano, $ciclo);
        $this->log('recuperacao_cobranca_cliente', ['cliente_id'=>$clienteId,'cobranca_id'=>$cobrancaId,'sucesso'=>!empty($resultado['sucesso']),'reconciliada'=>!empty($resultado['reconciliada'])]);
        if(!empty($resultado['sucesso'])){
            $resultado['mensagem'] = 'Link de pagamento disponível. Você já pode continuar a regularização.';
        }else{
            $resultado['mensagem'] = 'Não foi possível gerar o link de pagamento. Tente novamente ou entre em contato com o suporte.';
        }
        return $resultado;
    }

    private function verificarMensalidadeComAbatimento(array $cobranca): array
    {
        $idExterno = (string) $cobranca['COB_ProviderPaymentId'];
        $resposta = $this->asaas->consultarCobranca($idExterno);
        $payment = $resposta['response'] ?? [];
        if (empty($resposta['sucesso']) || ($payment['id'] ?? '') !== $idExterno) {
            return ['sucesso' => false, 'mensagem' => 'Não foi possível verificar o pagamento da mensalidade no Asaas.'];
        }
        $status = $payment['status'] ?? '';
        if (!in_array($status, ['RECEIVED', 'CONFIRMED'], true)) {
            return ['sucesso' => false, 'mensagem' => 'O Asaas ainda não confirmou o pagamento da mensalidade.'];
        }

        $this->processarPagamentoWebhook(['event' => 'PAYMENT_' . $status, 'payment' => $payment]);
        $atualizada = $this->cobrancas->buscar((int) $cobranca['COB_ID']);
        if (($atualizada['COB_Status'] ?? '') !== 'pago') {
            return ['sucesso' => false, 'mensagem' => 'O pagamento foi localizado e ainda precisa de conciliação.'];
        }

        return ['sucesso' => true, 'status' => 'pago', 'mensagem' => 'Pagamento da mensalidade confirmado pelo Asaas.'];
    }

    private function validarPagamentoComAbatimento(array $cobranca, array $payment): void
    {
        $clienteAsaas = (string) ($cobranca['COB_ProviderCustomerId'] ?? '');
        if ($clienteAsaas === '' || ($payment['customer'] ?? '') !== $clienteAsaas
            || ($payment['externalReference'] ?? '') !== $this->referenciaExternaAtual($cobranca)
            || !in_array($payment['status'] ?? '', ['RECEIVED', 'CONFIRMED'], true)
            || $this->valorProviderEmCentavos($payment['value'] ?? null) !== $this->valorEmCentavos($cobranca['COB_Valor'])) {
            throw new \DomainException('Os dados do pagamento divergem da mensalidade com abatimento.');
        }
    }

    public function cancelarAssinatura(int $assinaturaId, ?string $motivo = null): array
    {
        $assinatura = $this->assinaturas->buscarPorId($assinaturaId);
        if(!$assinatura){ throw new \DomainException('Assinatura não encontrada.'); }
        $this->assinaturas->cancelar($assinaturaId);
        $this->log('cancelamento_assinatura', ['assinatura_id'=>$assinaturaId, 'motivo'=>$motivo]);
        return ['sucesso'=>true];
    }

    private function integrarCobrancaAsaas(int $clienteId, int $cobrancaId, array $plano, string $ciclo): array
    {
        return $this->cobrancas->comLockIntegracao($cobrancaId, function() use ($clienteId, $cobrancaId, $plano, $ciclo){
            $cliente = $this->clientes->buscar($clienteId);
            $cobranca = $this->cobrancas->buscar($cobrancaId);
            if(!$cliente || !$cobranca){ throw new \RuntimeException('Cliente ou cobrança não encontrada.'); }
            if (($cobranca['COB_ProviderStatus'] ?? '') === 'quitado_credito_pre_pago'
                && $cobranca['COB_Status'] === 'pago') {
                return ['sucesso' => true, 'status' => 'pago', 'mensagem' => 'Mensalidade quitada com créditos pré-pagos.'];
            }
            if (($cobranca['COB_Status'] ?? '') === 'pago') {
                return ['sucesso' => true, 'status' => 'pago', 'mensagem' => 'Cobrança já paga.'];
            }
            $referencia = $this->referenciaExternaAtual($cobranca);
            if(($cobranca['COB_Status'] ?? '') === 'cancelado'){
                $reprocessamento = $this->prepararCobrancaCanceladaParaRetry($cobranca, $referencia);
                if(!$reprocessamento['sucesso']){ return $reprocessamento; }
                $referencia = $reprocessamento['referencia'];
                $cobranca = $this->cobrancas->buscar($cobrancaId);
            }
            if(!empty($cobranca['COB_ProviderPaymentId']) && $this->linkPagamentoValido($cobranca['COB_LinkPagamento'] ?? null)){
                return ['sucesso'=>true,'reconciliada'=>true,'mensagem'=>'Cobrança já integrada.'];
            }
            $cobranca = $this->prepararDescontosDaCobranca($clienteId, $cobranca, $plano, $ciclo);
            if (($cliente['CLI_AbaterSaldoPrePago'] ?? 'N') === 'S'
                && ($cobranca['COB_Tipo'] ?? '') === 'mensalidade'
                && empty($cobranca['COB_ProviderPaymentId'])
                && array_key_exists('COB_CreditoPrePagoCentavos', $cobranca)
                && $cobranca['COB_CreditoPrePagoCentavos'] === null
                && ($cobranca['COB_ProviderStatus'] ?? '') === 'local_pendente') {
                $cobranca = $this->aplicarSaldoNaMensalidade($cobrancaId);
                if ($cobranca['COB_Status'] === 'pago') {
                    return ['sucesso' => true, 'status' => 'pago', 'mensagem' => 'Mensalidade quitada com créditos pré-pagos.'];
                }
            }
            $vencimentoRecuperacao = $this->recorrencia->vencimentoEfetivoGateway($cobranca['COB_DataVencimento']);

            $pagamento = null;
            $providerPaymentId = trim((string) ($cobranca['COB_ProviderPaymentId'] ?? ''));
            if($providerPaymentId !== ''){
                $consultaPorId = $this->asaas->consultarCobranca($providerPaymentId);
                if(!empty($consultaPorId['sucesso']) && !empty($consultaPorId['response']['id'])){
                    $pagamento = $consultaPorId['response'];
                }elseif((int) ($consultaPorId['http_code'] ?? 0) !== 404){
                    $this->registrarFalhaGateway($cobrancaId, 'erro_reconciliacao', $consultaPorId, $referencia);
                    return ['sucesso'=>false,'mensagem'=>'Não foi possível confirmar a situação da cobrança. Tente novamente em instantes.'];
                }
            }

            $customerId = trim((string) ($cliente['CLI_ProviderCustomerId'] ?? ''));
            if($customerId === ''){
                $respostaCliente = $this->asaas->criarOuAtualizarCliente($cliente);
                if(empty($respostaCliente['sucesso']) || empty($respostaCliente['response']['id'])){
                    $this->registrarFalhaGateway($cobrancaId, 'erro_cliente', $respostaCliente, $referencia);
                    $this->liberarDescontoIndicacao($cobranca, 'falha_criacao_cliente_asaas');
                    return ['sucesso'=>false,'mensagem'=>'Não foi possível gerar a cobrança automaticamente. Verifique os dados cadastrais ou entre em contato com o suporte.'];
                }
                $customerId = $respostaCliente['response']['id'];
                $this->clientes->atualizarProviderPagamento($clienteId, 'asaas', $customerId);
                $cliente['CLI_ProviderCustomerId'] = $customerId;
            }

            $consulta = ['sucesso'=>true,'response'=>['data'=>[]]];
            if(!$pagamento){
                $consulta = $this->asaas->buscarCobrancaPorReferenciaExterna($referencia);
                if(empty($consulta['sucesso'])){
                    $this->registrarFalhaGateway($cobrancaId, 'erro_reconciliacao', $consulta, $referencia, $customerId);
                    return ['sucesso'=>false,'mensagem'=>'Não foi possível confirmar a situação da cobrança no Asaas. Tente novamente em instantes.'];
                }
                $pagamento = $this->primeiraCobrancaEncontrada($consulta);
            }
            while($pagamento && $this->pagamentoExternoCancelado($pagamento)){
                $tentativa = $this->numeroTentativa($referencia) + 1;
                $referencia = 'cobranca_' . $cobrancaId . '_tentativa_' . $tentativa;
                $this->cobrancas->prepararReprocessamento($cobrancaId, $tentativa);
                $consulta = $this->asaas->buscarCobrancaPorReferenciaExterna($referencia);
                if(empty($consulta['sucesso'])){
                    $this->registrarFalhaGateway($cobrancaId, 'erro_reconciliacao', $consulta, $referencia, $customerId);
                    return ['sucesso'=>false,'mensagem'=>'Não foi possível confirmar a situação da cobrança no Asaas. Tente novamente em instantes.'];
                }
                $pagamento = $this->primeiraCobrancaEncontrada($consulta);
            }
            $reconciliada = (bool) $pagamento;
            if(!$pagamento){
                if ($this->cobrancas instanceof Cobranca && ($cobranca['COB_Tipo'] ?? '') === 'mensalidade') {
                    $mes = new \DateTimeImmutable('first day of this month midnight');
                    $this->transacao->executar(fn () => $this->cobrancas->registrarExcedenteDoMesAnterior(
                        $cobrancaId, $mes->format('Y-m-d'), $mes->modify('+1 month')->format('Y-m-d'),
                        $mes->modify('-1 month')->format('Ym')
                    ));
                    $cobranca = $this->cobrancas->buscar($cobrancaId);
                    if (!$cobranca || !in_array($cobranca['COB_Status'], ['pendente', 'vencido'], true)) {
                        return ['sucesso' => false, 'mensagem' => 'A cobrança deixou de estar em aberto.'];
                    }
                }
                $this->persistirVencimentoEfetivo($cobrancaId, $vencimentoRecuperacao);
                $cobranca['COB_DataVencimentoEfetivo'] = $vencimentoRecuperacao;
                $cobranca['descricao'] = ($cobranca['COB_Origem'] ?? '') === 'partner_api'
                    ? (string) ($plano['PLA_Nome'] ?? 'Partner API')
                    : 'Mensalidade ' . ($plano['PLA_Nome'] ?? 'Disparador.net');
                if (!empty($cobranca['COB_CompetenciaExcedente'])) {
                    $competencia = \DateTimeImmutable::createFromFormat('!Ym', $cobranca['COB_CompetenciaExcedente']);
                    $cobranca['descricao'] .= "\nExcedente de mensagens de " . $competencia->format('m/Y')
                        . ': R$ ' . number_format(((int) $cobranca['COB_AdicionaisCentavos']) / 100, 2, ',', '.');
                }
                $resposta = $this->asaas->criarCobranca($cliente, $cobranca, $referencia);
                if(empty($resposta['sucesso']) || empty($resposta['response']['id'])){
                    $this->registrarFalhaGateway($cobrancaId, 'erro_cobranca', $resposta, $referencia, $customerId);
                    $this->liberarDescontoIndicacao($cobranca, 'falha_criacao_cobranca_asaas');
                    return ['sucesso'=>false,'mensagem'=>'Plano selecionado, mas o Asaas não retornou o link de pagamento. Tente novamente em instantes ou fale com o suporte.'];
                }
                $pagamento = $resposta['response'];
            }else{
                $vencimentoEfetivo = $this->vencimentoEfetivoReconciliado($pagamento, $cobranca, $vencimentoRecuperacao);
                $this->persistirVencimentoEfetivo($cobrancaId, $vencimentoEfetivo);
                $cobranca['COB_DataVencimentoEfetivo'] = $vencimentoEfetivo;
            }

            $pix = $this->asaas->buscarPixQrCode($pagamento['id']);
            $pixDados = !empty($pix['sucesso']) && is_array($pix['response']) ? $pix['response'] : [];
            $this->cobrancas->atualizarIntegracaoProvider($cobrancaId, ['provider'=>'asaas','provider_customer_id'=>$customerId,'provider_payment_id'=>$pagamento['id'],'provider_status'=>$pagamento['status'] ?? null,'provider_payload'=>$this->payloadProviderSeguro($pagamento),'link_pagamento'=>$pagamento['invoiceUrl'] ?? ($pagamento['bankSlipUrl'] ?? null),'pix_copia_cola'=>$pixDados['payload'] ?? null,'qr_code'=>$pixDados['encodedImage'] ?? null,'linha_digitavel'=>$pagamento['identificationField'] ?? null,'status'=>'pendente']);
            return ['sucesso'=>true,'reconciliada'=>$reconciliada,'mensagem'=>'Plano selecionado. A cobrança foi criada e o link de pagamento está disponível.'];
        });
    }

    private function aplicarSaldoNaMensalidade(int $cobrancaId): array
    {
        return $this->transacao->executar(function () use ($cobrancaId) {
            $cobranca = $this->cobrancas->buscarParaAtualizacao($cobrancaId);
            if ($cobranca['COB_Status'] === 'pago' || $cobranca['COB_CreditoPrePagoCentavos'] !== null) {
                return $cobranca;
            }

            $clienteId = (int) $cobranca['CLI_ID'];
            $abatimento = (new CreditosPrePagoService())->abaterMensalidade(
                $clienteId, $cobrancaId, $this->valorEmCentavos($cobranca['COB_Valor'])
            );
            if (!$this->cobrancas->registrarComposicaoDesconto($cobrancaId, [
                'credito_pre_pago_centavos' => $abatimento['credito_centavos'],
                'valor' => $this->centavosEmValor($abatimento['a_pagar_centavos']),
            ])) {
                throw new \RuntimeException('Não foi possível persistir o abatimento da cobrança.');
            }

            if ($abatimento['credito_centavos'] > 0 && $abatimento['a_pagar_centavos'] === 0) {
                if (!$this->cobrancas->atualizarIntegracaoProvider($cobrancaId, [
                    'status' => 'pago', 'data_pagamento' => date('Y-m-d H:i:s'),
                    'provider_status' => 'quitado_credito_pre_pago',
                ])) {
                    throw new \RuntimeException('Não foi possível quitar a cobrança por saldo pré-pago.');
                }
                if ((int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0) > 0) {
                    $this->servicoDescontosIndicacao()->confirmarUtilizacao('cobranca', (string) $cobrancaId);
                }
                $this->ativarAssinaturaDaCobranca($cobranca);
                $this->clientes->atualizarEstadoFinanceiro($clienteId, ['status_pagamento'=>'pago','status_cadastro'=>'ativo','ativo'=>'S']);
            }

            return $this->cobrancas->buscar($cobrancaId);
        });
    }

    private function prepararDescontosDaCobranca(int $clienteId, array $cobranca, array $plano, string $ciclo): array
    {
        if(array_key_exists('COB_ValorBaseCentavos', $cobranca) && $cobranca['COB_ValorBaseCentavos'] !== null){
            if((int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0) > 0){
                $this->servicoDescontosIndicacao()->garantirReservasDaReferencia(
                    'cobranca',
                    (string) $cobranca['COB_ID'],
                    (int) $cobranca['COB_DescontoIndicacaoCentavos']
                );
            }
            return $cobranca;
        }

        $valorBaseCentavos = $this->valorEmCentavos($cobranca['COB_Valor']);

        if(($plano['PLA_Publico'] ?? 'S') === 'N'){
            $this->cobrancas->registrarComposicaoDesconto((int) $cobranca['COB_ID'], [
                'valor_base_centavos'=>$valorBaseCentavos,
                'desconto_inicial_centavos'=>0,
                'desconto_indicacao_centavos'=>0,
                'adicionais_centavos'=>0,
                'ciclo'=>$ciclo,
                'valor'=>$this->centavosEmValor($valorBaseCentavos)
            ]);

            return $this->cobrancas->buscar((int) $cobranca['COB_ID']);
        }

        $primeiraCobranca = $this->descontoBoasVindas->clienteElegivel($clienteId, (int) $cobranca['COB_ID']);
        $descontoInicialCentavos = $primeiraCobranca
            ? $this->descontoBoasVindas->calcular($plano, $ciclo, $valorBaseCentavos)['desconto_centavos']
            : 0;
        $descontoIndicacaoCentavos = 0;

        if(!$primeiraCobranca){
            $resultado = $this->servicoDescontosIndicacao()->prepararDesconto(
                $clienteId,
                $ciclo,
                $valorBaseCentavos,
                'cobranca',
                (string) $cobranca['COB_ID']
            );
            $descontoIndicacaoCentavos = (int) ($resultado['desconto_total_centavos'] ?? 0);
        }

        $valorFinalCentavos = max(0, $valorBaseCentavos - $descontoInicialCentavos - $descontoIndicacaoCentavos);
        $this->cobrancas->registrarComposicaoDesconto((int) $cobranca['COB_ID'], [
            'valor_base_centavos'=>$valorBaseCentavos,
            'desconto_inicial_centavos'=>$descontoInicialCentavos,
            'desconto_indicacao_centavos'=>$descontoIndicacaoCentavos,
            'adicionais_centavos'=>0,
            'ciclo'=>$ciclo,
            'valor'=>$this->centavosEmValor($valorFinalCentavos)
        ]);

        return $this->cobrancas->buscar((int) $cobranca['COB_ID']);
    }

    private function reconciliarDescontoIndicacaoNoPagamento(array $cobranca, array $payment): void
    {
        if((int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0) <= 0){ return; }
        $decisao = $this->decidirUsoDescontoIndicacao($cobranca, $payment);
        if($decisao === 'utilizar'){
            $this->servicoDescontosIndicacao()->confirmarUtilizacao('cobranca', (string) $cobranca['COB_ID']);
            return;
        }
        if($decisao === 'liberar'){
            $this->liberarDescontoIndicacao($cobranca, 'pagamento_sem_desconto_indicacao');
        }
    }

    private function decidirUsoDescontoIndicacao(array $cobranca, array $payment): string
    {
        if(!array_key_exists('COB_ValorBaseCentavos', $cobranca) || $cobranca['COB_ValorBaseCentavos'] === null){
            return 'indeterminado';
        }

        $valorPago = $this->valorProviderEmCentavos($payment['value'] ?? null);
        if($valorPago === null){ return 'indeterminado'; }

        $valorNominal = max(0, (int) $cobranca['COB_ValorBaseCentavos'])
            + max(0, (int) ($cobranca['COB_AdicionaisCentavos'] ?? 0));
        $descontoInicial = max(0, (int) ($cobranca['COB_DescontoInicialCentavos'] ?? 0));
        $descontoIndicacao = max(0, (int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0));
        $creditoPrePago = max(0, (int) ($cobranca['COB_CreditoPrePagoCentavos'] ?? 0));
        $valorComIndicacao = max(0, $valorNominal - $descontoInicial - $descontoIndicacao - $creditoPrePago);
        $valorSemIndicacao = max(0, $valorNominal - $descontoInicial - $creditoPrePago);
        if ($creditoPrePago > 0) {
            return $valorPago === $valorComIndicacao ? 'utilizar' : 'indeterminado';
        }
        $valorOriginal = array_key_exists('originalValue', $payment) && $payment['originalValue'] !== null
            ? $this->valorProviderEmCentavos($payment['originalValue'])
            : null;

        // Asaas informa originalValue quando o valor efetivamente pago diverge do
        // original. Sem esse par, não é seguro atribuir o desconto à indicação.
        if($valorPago === $valorComIndicacao && $valorOriginal === $valorNominal){
            return 'utilizar';
        }
        if($valorPago === $valorSemIndicacao && ($valorOriginal === null || $valorOriginal === $valorNominal)){
            return 'liberar';
        }
        return 'indeterminado';
    }

    private function liberarDescontoIndicacao(array $cobranca, string $motivo): void
    {
        if((int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0) <= 0){ return; }
        $this->servicoDescontosIndicacao()->liberarReservas('cobranca', (string) $cobranca['COB_ID'], $motivo);
    }

    private function servicoDescontosIndicacao()
    {
        if(!$this->descontosIndicacao){ $this->descontosIndicacao = new IndicacaoDescontoService(); }
        return $this->descontosIndicacao;
    }

    private function servicoNotificacoesFinanceiras()
    {
        if(!$this->notificacoesFinanceiras){
            $this->notificacoesFinanceiras = new FinanceiroNotificacaoService($this->cobrancas, $this->assinaturas, $this->clientes, $this->planos);
        }
        return $this->notificacoesFinanceiras;
    }

    private function valorEmCentavos($valor): int
    {
        $texto = str_replace(',', '.', trim((string) $valor));
        if(!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $texto, $partes)){
            throw new \DomainException('Valor inválido para cobrança.');
        }
        return ((int) $partes[1] * 100) + (int) str_pad($partes[2] ?? '', 2, '0');
    }

    private function servicoAuditoriaIndicacao()
    {
        if(!$this->auditoriaIndicacao){ $this->auditoriaIndicacao = new IndicacaoAuditoriaService(); }
        return $this->auditoriaIndicacao;
    }

    private function processarIndicacaoNoPrimeiroPagamento(array $cobranca, \DateTimeInterface $pagoEm): void
    {
        $clienteId = (int) ($cobranca['CLI_ID'] ?? 0);
        if($clienteId <= 0 || $this->cobrancas->contarPagasPorCliente($clienteId) !== 1){
            return;
        }

        if(!$this->primeiroPagamentoIndicacao){
            $this->primeiroPagamentoIndicacao = new IndicacaoPrimeiroPagamentoService();
        }
        $this->primeiroPagamentoIndicacao->processar($clienteId, $pagoEm);
    }

    private function valorManualEmCentavos($valor): int
    {
        if($valor === null || trim((string) $valor) === ''){ throw new \DomainException('Informe o valor efetivamente pago.'); }
        try{ $centavos = $this->valorEmCentavos($valor); }
        catch(\DomainException $e){ throw new \DomainException('Informe um valor pago válido.'); }
        if($centavos <= 0){ throw new \DomainException('Informe um valor pago maior que zero.'); }
        return $centavos;
    }

    private function composicaoCobranca(array $cobranca): array
    {
        $nominal = array_key_exists('COB_ValorBaseCentavos', $cobranca) && $cobranca['COB_ValorBaseCentavos'] !== null
            ? max(0, (int) $cobranca['COB_ValorBaseCentavos']) + max(0, (int) ($cobranca['COB_AdicionaisCentavos'] ?? 0))
            : $this->valorEmCentavos($cobranca['COB_Valor']);
        $inicial = max(0, (int) ($cobranca['COB_DescontoInicialCentavos'] ?? 0));
        $indicacao = max(0, (int) ($cobranca['COB_DescontoIndicacaoCentavos'] ?? 0));
        $creditoPrePago = max(0, (int) ($cobranca['COB_CreditoPrePagoCentavos'] ?? 0));
        return ['nominal_centavos'=>$nominal, 'desconto_inicial_centavos'=>$inicial, 'desconto_indicacao_centavos'=>$indicacao,
            'com_indicacao_centavos'=>max(0, $nominal - $inicial - $indicacao - $creditoPrePago), 'sem_indicacao_centavos'=>max(0, $nominal - $inicial - $creditoPrePago)];
    }

    private function valorProviderEmCentavos($valor): ?int
    {
        if($valor === null || $valor === ''){ return null; }
        if(is_int($valor)){ return $valor * 100; }
        if(is_float($valor)){ $valor = number_format($valor, 2, '.', ''); }
        try{
            return $this->valorEmCentavos($valor);
        }catch(\DomainException $e){
            return null;
        }
    }

    private function centavosEmValor(int $centavos): string
    {
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    private function primeiraCobrancaEncontrada(array $resposta): ?array
    {
        if(empty($resposta['sucesso']) || !is_array($resposta['response'] ?? null)){
            return null;
        }
        $dados = $resposta['response']['data'] ?? [];
        return is_array($dados) && isset($dados[0]) && is_array($dados[0]) ? $dados[0] : null;
    }

    private function garantirReativacaoPendente(int $clienteId, array $cobranca, array $plano, string $ciclo, $valor): void
    {
        $this->transacao->executar(function() use ($clienteId, $cobranca, $plano, $ciclo, $valor){
            $bloqueada = $this->cobrancas->buscarParaAtualizacao($cobranca['COB_ID']);
            if(!$bloqueada){ throw new \RuntimeException('Cobrança pendente não encontrada.'); }
            $assinatura = !empty($bloqueada['ASS_ID']) ? $this->assinaturas->buscarPorId($bloqueada['ASS_ID']) : null;
            $compativel = $assinatura
                && (int) $assinatura['CLI_ID'] === $clienteId
                && (int) $assinatura['PLA_ID'] === (int) $plano['PLA_ID']
                && $assinatura['ASS_Status'] === 'pendente';

            if(!$compativel){
                $this->assinaturas->criarOuAtualizarPorCliente($clienteId, $plano, 'pendente', [
                    'ciclo'=>$ciclo,
                    'valor'=>$valor,
                    'proxima_cobranca'=>date('Y-m-d', strtotime('+' . Plano::mesesPorCiclo($ciclo) . ' months'))
                ]);
                $assinatura = $this->assinaturas->buscarParaPagamento($clienteId, $plano['PLA_ID']);
            }
            if(!$assinatura || $assinatura['ASS_Status'] !== 'pendente'){
                throw new \LogicException('Não foi possível garantir uma assinatura pendente para a reativação.');
            }
            if((int) ($bloqueada['ASS_ID'] ?? 0) !== (int) $assinatura['ASS_ID']){
                if(!$this->cobrancas->vincularAssinatura($bloqueada['COB_ID'], $assinatura['ASS_ID'])){
                    throw new \RuntimeException('Não foi possível vincular a cobrança à assinatura pendente.');
                }
            }
            $this->clientes->atualizarEstadoFinanceiro($clienteId, ['ativo'=>'S','status_cadastro'=>'suspenso','status_pagamento'=>'pendente','plano'=>$plano['PLA_ID']]);
        });
    }

    private function prepararCobrancaCanceladaParaRetry(array $cobranca, string $referenciaAtual): array
    {
        $paymentId = trim((string) ($cobranca['COB_ProviderPaymentId'] ?? ''));
        if($paymentId === ''){
            $this->cobrancas->prepararReprocessamento($cobranca['COB_ID'], $this->numeroTentativa($referenciaAtual));
            return ['sucesso'=>true,'referencia'=>$referenciaAtual];
        }

        $consulta = $this->asaas->consultarCobranca($paymentId);
        if(!empty($consulta['sucesso']) && is_array($consulta['response'] ?? null)){
            $status = strtoupper((string) ($consulta['response']['status'] ?? ''));
            if(!$this->pagamentoExternoCancelado($consulta['response'])){
                $this->cobrancas->atualizarIntegracaoProvider($cobranca['COB_ID'], ['status'=>'pendente','provider_status'=>$status]);
                return ['sucesso'=>true,'referencia'=>$referenciaAtual];
            }
        }elseif((int) ($consulta['http_code'] ?? 0) !== 404){
            return ['sucesso'=>false,'mensagem'=>'Não foi possível consultar a cobrança cancelada no Asaas.'];
        }

        $tentativa = $this->numeroTentativa($referenciaAtual) + 1;
        $novaReferencia = 'cobranca_' . $cobranca['COB_ID'] . '_tentativa_' . $tentativa;
        $this->cobrancas->prepararReprocessamento($cobranca['COB_ID'], $tentativa);
        return ['sucesso'=>true,'referencia'=>$novaReferencia];
    }

    private function referenciaExternaAtual(array $cobranca): string
    {
        $base = 'cobranca_' . $cobranca['COB_ID'];
        if(($cobranca['COB_ProviderStatus'] ?? '') === 'reprocessamento_base'){ return $base; }
        if(preg_match('/^reprocessamento_tentativa_(\d+)$/', (string) ($cobranca['COB_ProviderStatus'] ?? ''), $match)){
            return $base . '_tentativa_' . (int) $match[1];
        }
        $payload = json_decode((string) ($cobranca['COB_ProviderPayload'] ?? ''), true);
        $referencia = $payload['payment']['externalReference'] ?? null;
        return is_string($referencia) && $referencia !== '' ? $referencia : $base;
    }

    private function numeroTentativa(string $referencia): int
    {
        return preg_match('/_tentativa_(\d+)$/', $referencia, $match) ? max(2, (int) $match[1]) : 1;
    }

    private function pagamentoExternoCancelado(array $pagamento): bool
    {
        return in_array(strtoupper((string) ($pagamento['status'] ?? '')), ['DELETED','REFUNDED','CANCELLED'], true);
    }

    private function linkPagamentoValido($link): bool
    {
        $partes = parse_url(trim((string) $link));
        return is_array($partes)
            && in_array(strtolower((string) ($partes['scheme'] ?? '')), ['http','https'], true)
            && !empty($partes['host'])
            && (bool) filter_var($link, FILTER_VALIDATE_URL);
    }

    private function reconciliarProximaCobranca(array $assinatura, string $cicloProcessado): void
    {
        $proxima = $this->recorrencia->calcularProximaData($assinatura['ASS_Ciclo'], $cicloProcessado);
        $this->assinaturas->avancarProximaCobrancaSeCiclo($assinatura['ASS_ID'], $cicloProcessado, $proxima);
    }

    public function integrarCobrancaPartner(int $cobrancaId, string $descricao): array
    {
        $cobranca=$this->cobrancas->buscar($cobrancaId);
        if(!$cobranca || ($cobranca['COB_Origem'] ?? '') !== 'partner_api'){
            throw new \DomainException('Cobrança Partner inválida.');
        }
        return $this->integrarCobrancaAsaas((int)$cobranca['CLI_ID'],$cobrancaId,[
            'PLA_Publico'=>'N',
            'PLA_Nome'=>$descricao
        ],'mensal');
    }

    private function aplicarPagamentoDaCobranca(array $cobranca): void
    {
        if(($cobranca['COB_Origem'] ?? '') === 'partner_api'){
            $this->parceiroFinanceiro->marcarPagamentoPartner($cobranca);
            return;
        }
        $this->ativarAssinaturaDaCobranca($cobranca);
    }

    private function ativarAssinaturaDaCobranca(array $cobranca): void
    {
        $id = (int) ($cobranca['ASS_ID'] ?? 0);
        $assinatura = $id > 0 ? $this->assinaturas->buscarPorId($id) : null;
        $valida = $assinatura
            && (int) $assinatura['CLI_ID'] === (int) $cobranca['CLI_ID']
            && (int) $assinatura['PLA_ID'] === (int) $cobranca['PLA_ID']
            && in_array($assinatura['ASS_Status'], ['pendente','ativa','vencida'], true);
        if(!$valida){
            $assinatura = $this->assinaturas->buscarPendenteMaisRecente($cobranca['CLI_ID'], $cobranca['PLA_ID']);
            if(!$assinatura){
                $this->log('erro_consistencia_pagamento', ['cobranca_id'=>$cobranca['COB_ID'], 'motivo'=>'assinatura_valida_ausente']);
                throw new \LogicException('Cobrança sem assinatura válida para ativação.');
            }
            $id = (int) $assinatura['ASS_ID'];
            if(!$this->cobrancas->vincularAssinatura($cobranca['COB_ID'], $id)){
                throw new \RuntimeException('Não foi possível vincular a cobrança à assinatura válida.');
            }
        }
        if(!$this->assinaturas->ativar($id)){
            throw new \RuntimeException('Não foi possível ativar a assinatura da cobrança.');
        }
    }

    private function statusCobrancaPorEvento(string $evento): ?string
    {
        return ['PAYMENT_RECEIVED'=>'pago','PAYMENT_CONFIRMED'=>'pago','PAYMENT_OVERDUE'=>'vencido','PAYMENT_DELETED'=>'cancelado','PAYMENT_REFUNDED'=>'cancelado'][$evento] ?? null;
    }

    private function resolverTransicaoWebhook(string $atual, string $evento, ?string $novo): array
    {
        if($novo === null){ return ['aplicar'=>false,'atual'=>$atual,'novo'=>$atual,'motivo'=>'evento_desconhecido']; }
        if($atual === $novo){ return ['aplicar'=>false,'atual'=>$atual,'novo'=>$atual,'motivo'=>'estado_ja_aplicado']; }
        if($atual === 'pago' && $evento !== 'PAYMENT_REFUNDED'){
            return ['aplicar'=>false,'atual'=>$atual,'novo'=>$atual,'motivo'=>'transicao_regressiva'];
        }
        if($atual === 'cancelado'){
            return ['aplicar'=>false,'atual'=>$atual,'novo'=>$atual,'motivo'=>'estado_terminal'];
        }
        $permitidas = [
            'pendente'=>['pago','vencido','cancelado'],
            'vencido'=>['pago','cancelado'],
            'pago'=>['cancelado']
        ];
        $aplicar = in_array($novo, $permitidas[$atual] ?? [], true);
        return ['aplicar'=>$aplicar,'atual'=>$atual,'novo'=>$aplicar ? $novo : $atual,'motivo'=>$aplicar ? 'aplicado' : 'transicao_invalida'];
    }

    private function payloadProviderSeguro(array $payload, ?array $decisao = null): string
    {
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : $payload;
        return json_encode(['event'=>$payload['event'] ?? null,'id'=>$payload['id'] ?? null,'decisao'=>$decisao,'payment'=>array_intersect_key($payment, array_flip(['id','customer','status','value','originalValue','netValue','billingType','dueDate','paymentDate','clientPaymentDate','confirmedDate','invoiceUrl','bankSlipUrl','externalReference']))], JSON_UNESCAPED_UNICODE);
    }

    private function registrarFalhaGateway(int $cobrancaId, string $status, array $resultado, string $referencia, ?string $customerId = null): void
    {
        $diagnostico = [
            'sucesso'=>(bool) ($resultado['sucesso'] ?? false),
            'http_code'=>(int) ($resultado['http_code'] ?? 0),
            'endpoint'=>mb_substr((string) ($resultado['endpoint'] ?? ''), 0, 255),
            'method'=>mb_substr((string) ($resultado['method'] ?? ''), 0, 12),
            'erro'=>$this->sanitizarTextoGateway($resultado['erro'] ?? ''),
            'externalReference'=>$referencia,
            'response'=>$this->sanitizarDadosGateway(is_array($resultado['response'] ?? null) ? $resultado['response'] : [])
        ];
        $dados = ['provider'=>'asaas','provider_status'=>$status,'provider_payload'=>json_encode($diagnostico, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        if($customerId !== null){ $dados['provider_customer_id'] = $customerId; }
        $this->cobrancas->atualizarIntegracaoProvider($cobrancaId, $dados);
        $this->log('erro_gateway', ['cobranca_id'=>$cobrancaId,'provider'=>'asaas','status'=>$status,'http_code'=>$diagnostico['http_code'],'endpoint'=>$diagnostico['endpoint'],'method'=>$diagnostico['method'],'erro'=>$diagnostico['erro'],'external_reference'=>$referencia]);
    }

    private function persistirVencimentoEfetivo(int $cobrancaId, string $data): void
    {
        if(!$this->cobrancas->definirVencimentoEfetivo($cobrancaId, $data)){
            throw new \RuntimeException('Não foi possível persistir o vencimento efetivo da cobrança.');
        }
    }

    private function vencimentoEfetivoReconciliado(array $pagamento, array $cobranca, string $fallback): string
    {
        foreach([$pagamento['dueDate'] ?? null, $cobranca['COB_DataVencimentoEfetivo'] ?? null, $fallback] as $data){
            $data = trim((string) $data);
            if(preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)){
                [$ano,$mes,$dia] = array_map('intval', explode('-', $data));
                if(checkdate($mes, $dia, $ano)){ return $data; }
            }
        }
        throw new \RuntimeException('O gateway não informou um vencimento efetivo válido.');
    }

    private function sanitizarDadosGateway(array $dados, int $nivel = 0): array
    {
        if($nivel >= 4){ return []; }
        $seguro = [];
        foreach(array_slice($dados, 0, 50, true) as $chave=>$valor){
            if(is_string($chave) && preg_match('/token|authorization|secret|password|senha|credential|api.?key/i', $chave)){ continue; }
            $chaveNumerica = is_int($chave) || ctype_digit((string) $chave);
            $permitida = $chaveNumerica || in_array((string) $chave, ['errors','error','code','description','message','status','id','externalReference','dueDate','value','billingType'], true);
            if(!$permitida){ continue; }
            if(is_array($valor)){
                $seguro[$chave] = $this->sanitizarDadosGateway($valor, $nivel + 1);
            }elseif(is_scalar($valor) || $valor === null){
                $seguro[$chave] = is_string($valor) ? $this->sanitizarTextoGateway($valor) : $valor;
            }
        }
        return $seguro;
    }

    private function sanitizarTextoGateway($texto): string
    {
        $texto = preg_replace('/[\r\n\t]+/', ' ', trim((string) $texto));
        $texto = preg_replace('/(token|authorization|bearer|secret|password|senha|credential|api.?key)\s*[:=]?\s*\S+/i', '$1=[removido]', $texto);
        return mb_substr($texto, 0, 500, 'UTF-8');
    }

    private function log(string $evento, array $dados): void
    {
        $dir = function_exists('diretorioLogsProjeto') ? diretorioLogsProjeto() : dirname(__DIR__, 2) . '/storage/logs';
        if(!is_dir($dir)){ mkdir($dir, 0770, true); }
        unset($dados['token'], $dados['access_token'], $dados['password']);
        error_log(json_encode(['data'=>date('Y-m-d H:i:s'),'evento'=>$evento,'dados'=>$dados], JSON_UNESCAPED_UNICODE) . PHP_EOL, 3, $dir . '/financeiro-workflow.log');
    }
}
