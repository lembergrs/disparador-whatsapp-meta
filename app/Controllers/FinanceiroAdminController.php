<?php

namespace Controllers;

use Core\Controller;
use Core\Auth;
use Core\Session;
use Models\Plano;
use Models\Cobranca;
use Models\Cliente;
use Services\FinanceiroWorkflowService;

class FinanceiroAdminController extends Controller
{
    public function index()
    {
        Auth::admin();

        $planoModel = new Plano();
        $cobrancaModel = new Cobranca();

        $clienteModel = new Cliente();

        $clientesFinanceiro =
            $clienteModel->listarFinanceiro();
        $cobrancas = $cobrancaModel->listar();
        $clientesComPrePago = [];
        foreach ($cobrancas as $cobranca) {
            if (($cobranca['COB_Origem'] ?? '') === \Models\PagamentoPrePago::ORIGEM
                && ($cobranca['COB_Status'] ?? '') === 'pago') {
                $clientesComPrePago[(int) $cobranca['CLI_ID']] = true;
            }
        }

        $this->view(
            'financeiro_admin/index',
            [
                'titulo' => 'Financeiro',
                'planos' => $planoModel->listarAtivos(),
                'cobrancas' => $cobrancas,
                'clientesComPrePago' => $clientesComPrePago,
                'clientesFinanceiro' => $clientesFinanceiro
            ]
        );
    }

    public function relatorioMensal()
    {
        Auth::admin();

        $mesAtual = new \DateTimeImmutable('first day of this month midnight');
        $selecionado = $_GET['mes'] ?? '';
        $mes = is_string($selecionado) ? \DateTimeImmutable::createFromFormat('!Y-m', $selecionado) : false;
        if (!$mes || $mes->format('Y-m') !== $selecionado || $mes > $mesAtual) {
            $mes = $mesAtual;
        }

        $this->view('financeiro_admin/relatorio_mensal', [
            'titulo' => 'Relatório mensal de pagamentos',
            'mes' => $mes,
            'mesAtual' => $mesAtual,
            'relatorio' => (new \Services\RelatorioFinanceiroMensalService(new Cobranca()))->gerar($mes),
        ]);
    }

    public function cancelamentoPrePago()
    {
        Auth::admin();
        $clienteId = filter_input(INPUT_GET, 'cliente_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $servico = new \Services\CancelamentoPrePagoService();
        $pagina = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        if (!$clienteId) {
            $this->view('financeiro_admin/cancelamentos_pre_pago', [
                'titulo' => 'Cancelamentos pré-pagos',
                'listagem' => $servico->listar($pagina),
            ]);
            return;
        }

        $cliente = (new Cliente())->buscar($clienteId);
        if (!$cliente) {
            Session::flash('error', 'Cliente não encontrado.');
            $this->redirect('financeiroAdmin/cancelamentoPrePago');
            return;
        }
        $cancelamento = $servico->buscar($clienteId);
        $vagasPrePago = [];
        $plano = (new Plano())->buscar((int) ($cliente['CLI_Plano_DR'] ?? 0)) ?: [];
        if ($cancelamento || \Services\PlanoPrePagoConfigService::ehPrePago($plano)
            || ($cliente['CLI_AbaterSaldoPrePago'] ?? 'N') === 'S') {
            $vagasPrePago = (new \Services\DevolucaoVagaPrePagoService())->listar($clienteId);
        }

        $this->view('financeiro_admin/cancelamento_pre_pago', [
            'titulo' => 'Cancelamento pré-pago',
            'cliente' => $cliente,
            'cancelamento' => $cancelamento,
            'vagasPrePago' => $vagasPrePago,
            'pagina' => $pagina,
        ]);
    }

    public function atualizarCancelamentoPrePago()
    {
        $this->validarCsrfPost();
        Auth::admin();
        Auth::bloquearAcaoSensivelEmImpersonacao();
        $clienteId = filter_input(INPUT_POST, 'cliente_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $administradorId = (int) (Auth::usuario()['id'] ?? 0);

        try {
            $servico = new \Services\CancelamentoPrePagoService();
            $acao = $_POST['acao'] ?? '';
            if ($acao === 'apurar') {
                $servico->apurar($clienteId);
                Session::flash('success', 'Saldo apurado.');
            } elseif ($acao === 'aprovar') {
                $servico->aprovarDevolucao($clienteId, $administradorId);
                Session::flash('success', 'Devolução aprovada e saldo reservado.');
            } elseif ($acao === 'aprovar_vaga') {
                $vagaId = filter_input(INPUT_POST, 'vaga_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
                (new \Services\DevolucaoVagaPrePagoService())->aprovar($clienteId, $vagaId, $administradorId);
                Session::flash('success', 'Devolução aprovada e vaga retirada do limite de usuários.');
            } elseif (in_array($acao, ['confirmar', 'confirmar_vaga'], true)) {
                $valor = $_POST['valor_pago'] ?? '';
                if (!is_string($valor) || !preg_match('/^([0-9]{1,8})(?:[,.]([0-9]{1,2}))?$/D', trim($valor), $partes)) {
                    throw new \DomainException('Informe o valor efetivamente devolvido.');
                }
                $centavos = (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '', 2, '0');
                $referencia = is_string($_POST['referencia'] ?? null) ? $_POST['referencia'] : '';
                if ($acao === 'confirmar_vaga') {
                    $vagaId = filter_input(INPUT_POST, 'vaga_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
                    (new \Services\DevolucaoVagaPrePagoService())->confirmar($clienteId, $vagaId, $administradorId, $centavos, $referencia);
                    Session::flash('success', 'Devolução da vaga confirmada.');
                } else {
                    $servico->registrarDevolucaoConfirmada($clienteId, $administradorId, $referencia, $centavos);
                    Session::flash('success', 'Devolução confirmada e saldo baixado.');
                }
            } else {
                throw new \DomainException('Ação inválida para o cancelamento.');
            }
        } catch (\DomainException $e) {
            Session::flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[financeiroAdmin/atualizarCancelamentoPrePago] ' . get_class($e));
            Session::flash('error', 'Não foi possível atualizar o cancelamento.');
        }

        $pagina = filter_input(INPUT_POST, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $this->redirect('financeiroAdmin/cancelamentoPrePago&cliente_id=' . $clienteId . '&pagina=' . $pagina);
    }

    public function salvarPlano()
    {
        $this->validarCsrfPost();

        Auth::admin();

        if($_SERVER['REQUEST_METHOD'] != 'POST'){
            $this->redirect('financeiroAdmin');
        }

        if(trim((string) ($_POST['valor_mensal'] ?? '')) === ''){
            Session::flash(
                'error',
                'Informe o valor mensal do plano.'
            );

            $this->redirect('financeiroAdmin');
        }

        $planoModel = new Plano();

        $planoModel->salvar([
            'nome' => $_POST['nome'],
            'periodicidade' => $_POST['periodicidade'],
            'valor_mensal' => $_POST['valor_mensal'] ?? $_POST['valor'] ?? '',
            'valor_trimestral' => $_POST['valor_trimestral'] ?? '',
            'valor_semestral' => $_POST['valor_semestral'] ?? '',
            'valor_anual' => $_POST['valor_anual'] ?? '',
            'numeros' => $_POST['numeros'],
            'usuarios' => $_POST['usuarios'],
            'mensagens' => $_POST['mensagens'],
            'excedente' => $_POST['excedente'],
            'cor' => $_POST['cor'],
            'publico' => !empty($_POST['publico']) ? 'S' : 'N'
        ]);

        Session::flash(
            'success',
            'Plano salvo com sucesso.'
        );

        $this->redirect('financeiroAdmin');
    }

    public function editarPlano()
    {
        $this->validarCsrfPost();

        Auth::admin();

        if($_SERVER['REQUEST_METHOD'] != 'POST'){
            $this->redirect('financeiroAdmin');
        }

        $id = (int) ($_POST['plano_id'] ?? 0);

        if(!$id){

            Session::flash(
                'error',
                'Plano inválido.'
            );

            $this->redirect('financeiroAdmin');
        }

        $planoModel = new Plano();
        $plano = $planoModel->buscar($id);
        if (!$plano) {
            Session::flash('error', 'Plano inválido.');
            $this->redirect('financeiroAdmin');
        }

        if (\Services\PlanoPrePagoConfigService::ehPrePago($plano)) {
            $dados = [
                'PLA_Nome' => trim((string) ($_POST['nome'] ?? '')),
                'PLA_LimiteNumeros' => $_POST['numeros'] ?? '',
                'PLA_LimiteUsuarios' => $_POST['usuarios'] ?? '',
                'PLA_Cor' => $_POST['cor'] ?? '',
                'PLA_Publico' => empty($_POST['publico']) ? 'N' : 'S',
            ];
            foreach (['Ativacao', 'Disparo', 'RecargaMinima', 'UsuarioAdicional'] as $campo) {
                $valor = str_replace(',', '.', trim((string) ($_POST['pre_pago_' . $campo] ?? '')));
                $dados['PLA_' . $campo . 'Centavos'] = preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,2})?$/D', $valor)
                    ? (int) round((float) $valor * 100)
                    : 0;
            }

            try {
                \Services\PlanoPrePagoConfigService::parametros($dados + $plano);
                if ($dados['PLA_Nome'] === '') {
                    throw new \DomainException();
                }
                if (!$planoModel->editarPrePago($id, $dados)) {
                    throw new \RuntimeException();
                }
                Session::flash('success', 'Plano pré-pago atualizado com sucesso.');
            } catch (\DomainException $e) {
                Session::flash('error', 'Preencha o nome, os limites e os quatro valores positivos do plano pré-pago.');
            } catch (\RuntimeException $e) {
                Session::flash('error', 'Não foi possível atualizar o plano pré-pago.');
            }
            $this->redirect('financeiroAdmin');
        }

        if(trim((string) ($_POST['valor_mensal'] ?? '')) === ''){
            Session::flash(
                'error',
                'Informe o valor mensal do plano.'
            );

            $this->redirect('financeiroAdmin');
        }

        $planoModel->editar($id, [
            'nome' => $_POST['nome'],
            'periodicidade' => $_POST['periodicidade'],
            'valor_mensal' => $_POST['valor_mensal'] ?? $_POST['valor'] ?? '',
            'valor_trimestral' => $_POST['valor_trimestral'] ?? '',
            'valor_semestral' => $_POST['valor_semestral'] ?? '',
            'valor_anual' => $_POST['valor_anual'] ?? '',
            'numeros' => $_POST['numeros'],
            'usuarios' => $_POST['usuarios'],
            'mensagens' => $_POST['mensagens'],
            'excedente' => $_POST['excedente'],
            'cor' => $_POST['cor'],
            'publico' => !empty($_POST['publico']) ? 'S' : 'N'
        ]);

        Session::flash(
            'success',
            'Plano atualizado com sucesso.'
        );

        $this->redirect('financeiroAdmin');
    }

    public function inativarPlano()
    {
        $this->validarCsrfPost();

        Auth::admin();

        $id = (int) ($_GET['id'] ?? 0);

        if(!$id){

            Session::flash(
                'error',
                'Plano inválido.'
            );

            $this->redirect('financeiroAdmin');
        }

        $planoModel = new Plano();

        $planoModel->inativar($id);

        Session::flash(
            'success',
            'Plano inativado com sucesso.'
        );

        $this->redirect('financeiroAdmin');
    }

    public function marcarPago()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            (new FinanceiroWorkflowService())->confirmarPagamentoManual((int) ($_GET['id'] ?? 0), [
                'valor_pago'=>$_POST['valor_pago'] ?? null,
                'decisao_indicacao'=>$_POST['decisao_indicacao'] ?? null,
                'motivo'=>$_POST['motivo'] ?? null,
                'confirmar_valor_divergente'=>$_POST['confirmar_valor_divergente'] ?? null,
                'usuario_id'=>Auth::usuario()['id'] ?? null
            ]);
            Session::flash('success', 'Pagamento lançado com sucesso.');
        }catch(\Throwable $e){
            Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Não foi possível lançar o pagamento.');
        }
        $this->redirect('financeiroAdmin#tabCobrancas');
    }

    public function cancelarCobranca()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            (new FinanceiroWorkflowService())->cancelarCobranca((int) ($_GET['id'] ?? 0));
            Session::flash('success', 'Cobrança cancelada.');
        }catch(\Throwable $e){
            error_log('Erro ao cancelar cobrança: ' . $e->getMessage());
            Session::flash('error', 'Não foi possível cancelar a cobrança.');
        }
        $this->redirect('financeiroAdmin#tabCobrancas');
    }


    public function processarVencimentos()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            $resultado = (new FinanceiroWorkflowService())->processarVencimentos();
            Session::flash('success', 'Vencimentos processados com sucesso. Cobranças vencidas: ' . $resultado['cobrancas_vencidas'] . ' | Assinaturas vencidas: ' . $resultado['assinaturas_vencidas'] . ' | Clientes atualizados: ' . $resultado['clientes_atualizados'] . '.');
        }catch(\Throwable $e){ Session::flash('error', 'Erro ao processar vencimentos financeiros.'); }
        $this->redirect('financeiroAdmin#tabCobrancas');
    }


    public function gerarCobrancasRecorrentes()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            $resultado = (new FinanceiroWorkflowService())->gerarCobrancasRecorrentes();
            Session::flash('success', 'Cobranças recorrentes processadas. Geradas: ' . $resultado['cobrancas_geradas'] . ' | Assinaturas processadas: ' . $resultado['assinaturas_processadas'] . ' | Ignoradas por duplicidade: ' . $resultado['cobrancas_ignoradas_duplicidade'] . ' | Erros: ' . $resultado['erros'] . '.');
        }catch(\Throwable $e){ Session::flash('error', 'Erro ao gerar cobranças recorrentes.'); }
        $this->redirect('financeiroAdmin#tabCobrancas');
    }

    public function alterarPlanoCliente()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            $resultado = (new FinanceiroWorkflowService())->alterarPlanoCliente((int) ($_POST['cliente_id'] ?? 0), (int) ($_POST['plano_id'] ?? 0), (string) ($_POST['ciclo'] ?? 'mensal'));
            if(!empty($resultado['cortesia'])){
                Session::flash('success', 'Plano privado gratuito atribuído e ativado sem geração de cobrança.');
            }elseif(!empty($resultado['aguardando_pagamento'])){
                $mensagem = !empty($resultado['sucesso'])
                    ? 'Plano privado atribuído. A primeira cobrança foi gerada e a ativação ocorrerá após a confirmação do pagamento.'
                    : 'Plano privado atribuído e cobrança registrada, mas não foi possível concluir a integração com o Asaas. Verifique a cobrança pendente.';
                Session::flash(!empty($resultado['sucesso']) ? 'success' : 'error', $mensagem);
            }else{
                Session::flash('success', 'Plano do cliente atualizado.');
            }
        }catch(\Throwable $e){ Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Erro ao atualizar plano do cliente.'); }
        $this->redirect('financeiroAdmin#tabClientes');
    }

    public function suspenderCliente()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            (new Cliente())->atualizarEstadoFinanceiro((int) ($_GET['id'] ?? 0), ['status_cadastro'=>'suspenso']);
            Session::flash('success', 'Cliente suspenso.');
        }catch(\Throwable $e){
            error_log('Erro ao suspender cliente: ' . $e->getMessage());
            Session::flash('error', 'Não foi possível suspender o cliente.');
        }
        $this->redirect('financeiroAdmin#tabClientes');
    }
    public function reativarCliente()
    {
        $this->validarCsrfPost();
        Auth::admin();
        try{
            (new FinanceiroWorkflowService())->reativarContrato((int) ($_GET['id'] ?? 0));
            Session::flash('success', 'Cliente reativado e nova cobrança gerada.');
        }catch(\Throwable $e){ Session::flash('error', $e instanceof \DomainException ? $e->getMessage() : 'Não foi possível reativar o contrato.'); }
        $this->redirect('financeiroAdmin#tabClientes');
    }

}
