<?php
// Define o valor base da mensalidade e a data de vencimento

ini_set('display_errors', 0);
ini_set('display_startup_errors', 1);
date_default_timezone_set('America/Sao_Paulo');

const VENCIMENTO_DIA = 10;
const MULTA_PERCENTUAL = 0.05; // 5%
const JUROS_DIARIO_PERCENTUAL = 0.002; // 0.2%
const QTD_PROXIMAS_EXIBIR = 6; // Quantidade de próximas mensalidades exibidas

// 1. Pega e normaliza o parâmetro 'sistema'
$sistema = isset($_GET['sistema']) ? strtolower(trim($_GET['sistema'])) : '';
$nome_motel = '';

// 2. Inclui o arquivo de conexão correto (volta uma pasta)
$conexao_path = '';
switch ($sistema) {
    case 'abelardo':
        $conexao_path = '../conexaoAbelardo.php';
        $nome_motel = 'Motel Abelardo';
        break;
    case 'toledo':
        $conexao_path = '../conexao2.php';
        $nome_motel = 'Motel Toledo';
        break;
    case 'xanxere':
        $conexao_path = '../conexaoXanxere.php';
        $nome_motel = 'Motel Xanxerê';
        break;
    case 'venus':
        $conexao_path = '../conexaoVenus.php';
        $nome_motel = 'Motel Venus de Acreúna';
        break;
    default:
        registrarAcessoLog('Acesso Inválido', $sistema);
        die('<div style="padding: 20px; color: red;">Sistema não reconhecido. Parâmetro inválido.</div>');
}
registrarAcessoLog($nome_motel, $sistema);

if (!file_exists($conexao_path)) {
    die('<div style="padding: 20px; color: red;">Arquivo de conexão não encontrado: ' . htmlspecialchars($conexao_path) . '</div>');
}

include $conexao_path;
$conn = conectarAoBanco();

function nomeMesCurto(int $mes): string {
    $meses = [
        1 => 'Jan', 2 => 'Fev', 3 => 'Mar', 4 => 'Abr',
        5 => 'Mai', 6 => 'Jun', 7 => 'Jul', 8 => 'Ago',
        9 => 'Set', 10 => 'Out', 11 => 'Nov', 12 => 'Dez'
    ];
    return $meses[$mes] ?? str_pad((string)$mes, 2, '0', STR_PAD_LEFT);
}

function calcularValorMes(float $valorBase, int $ano): float {
    if ($ano >= 2027) {
        return round($valorBase * 1.14, 2);
    }
    return round($valorBase, 2);
}

// Variáveis de inicialização e totalização
$hoje = new DateTime();
$valor_base_mensalidade = 200.00;
$valor_total_mensalidades = 0.0;
$valor_total_multa = 0.0;
$valor_total_juros = 0.0;
$valor_total_a_pagar = 0.0;
$meses_em_aberto = 0;
$cobranca_detalhada = [];
$proximas_mensalidades = [];
$historico_pagamentos = [];
$data_vencimento_mais_antigo = null;
$ultima_referencia_paga_pt = null;
$referente_final_aberto_iso = date('Y-m-01');

try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception("A conexão MySQLi não foi inicializada corretamente.");
    }

    // 3.1 Busca o valor do pagamento MAIS ANTIGO APROVADO (valor base contratado)
    $sql_first_paid = "SELECT valor, referente FROM mensalidade WHERE status = 'approved' ORDER BY referente ASC LIMIT 1";
    $result_first_paid = $conn->query($sql_first_paid);

    $first_payment = null;
    if ($result_first_paid && $result_first_paid->num_rows > 0) {
        $first_payment = $result_first_paid->fetch_assoc();
        $result_first_paid->free();
    }

    $valor_base_mensalidade = $first_payment ? (float)$first_payment['valor'] : 200.00;

    // Verifica se o módulo fiscal está ativo
    $has_fiscal = false;
    $sql_fiscal = "SELECT status_modulo_fiscal FROM configuracoes LIMIT 1";
    $result_fiscal = $conn->query($sql_fiscal);
    if ($result_fiscal && $result_fiscal->num_rows > 0) {
        $row_fiscal = $result_fiscal->fetch_assoc();
        if ($row_fiscal['status_modulo_fiscal'] == 1 || $row_fiscal['status_modulo_fiscal'] == 'true') {
            $has_fiscal = true;
        }
        $result_fiscal->free();
    }

    if ($has_fiscal) {
        $valor_base_mensalidade += 100.00;
    }

    // 3.2 Busca último pagamento aprovado
    $sql_last_paid = "SELECT referente FROM mensalidade WHERE status = 'approved' ORDER BY referente DESC LIMIT 1";
    $result_last_paid = $conn->query($sql_last_paid);

    $last_payment = null;
    if ($result_last_paid && $result_last_paid->num_rows > 0) {
        $last_payment = $result_last_paid->fetch_assoc();
        $result_last_paid->free();
    }

    // Busca histórico dos últimos 6 pagamentos aprovados
    $sql_hist = "SELECT referente, valor, atualizado_em FROM mensalidade WHERE status = 'approved' ORDER BY referente DESC LIMIT 6";
    $res_hist = $conn->query($sql_hist);
    if ($res_hist) {
        while ($row = $res_hist->fetch_assoc()) {
            $dtRef = new DateTime($row['referente']);
            $historico_pagamentos[] = [
                'referente' => $dtRef->format('m/Y'),
                'referente_nome' => nomeMesCurto((int)$dtRef->format('n')) . '/' . $dtRef->format('Y'),
                'valor' => (float)$row['valor'],
                'pago_em' => !empty($row['atualizado_em']) ? date('d/m/Y', strtotime($row['atualizado_em'])) : null
            ];
        }
        $res_hist->free();
    }

    if ($last_payment) {
        $dtUltimoPago = new DateTime($last_payment['referente']);
        $ultima_referencia_paga_pt = nomeMesCurto((int)$dtUltimoPago->format('n')) . '/' . $dtUltimoPago->format('Y');
        $mes_iterator = clone $dtUltimoPago;
        $mes_iterator->modify('first day of next month');
    } else {
        $mes_iterator = new DateTime("first day of this month");
    }

    // Ponto de parada das cobranças em aberto: até o mês atual
    $mes_parada = clone $hoje;

    // 3.3 LOOP para calcular a cobrança de CADA MÊS em aberto
    while ($mes_iterator < $mes_parada) {
        $meses_em_aberto++;

        $vencimento = clone $mes_iterator;
        $vencimento->setDate((int)$vencimento->format('Y'), (int)$vencimento->format('m'), VENCIMENTO_DIA);

        $inicio_cobranca_atraso = clone $vencimento;
        $inicio_cobranca_atraso->modify('+1 day');

        $ano_referencia = (int)$mes_iterator->format('Y');
        $valor_mensalidade = calcularValorMes($valor_base_mensalidade, $ano_referencia);
        $multa_mensal = 0.0;
        $juros_mensal = 0.0;
        $dias_atraso_mensal = 0;

        if ($hoje >= $inicio_cobranca_atraso) {
            if ($data_vencimento_mais_antigo === null) {
                $data_vencimento_mais_antigo = clone $vencimento;
            }
            $interval = $hoje->diff($vencimento);
            $dias_atraso_mensal = $interval->days;
            $multa_mensal = $valor_mensalidade * MULTA_PERCENTUAL;
            $juros_mensal = $valor_mensalidade * JUROS_DIARIO_PERCENTUAL * $dias_atraso_mensal;
        }

        $cobranca_detalhada[] = [
            'referente' => $mes_iterator->format('m/Y'),
            'referente_iso' => $mes_iterator->format('Y-m-01'),
            'valor_base' => $valor_mensalidade,
            'multa' => $multa_mensal,
            'juros' => $juros_mensal,
            'total' => $valor_mensalidade + $multa_mensal + $juros_mensal,
            'vencimento' => clone $vencimento,
            'atraso_dias' => $dias_atraso_mensal
        ];

        $valor_total_mensalidades += $valor_mensalidade;
        $valor_total_multa += $multa_mensal;
        $valor_total_juros += $juros_mensal;

        $referente_final_aberto_iso = $mes_iterator->format('Y-m-01');
        $mes_iterator->modify('+1 month');
    }

    // 3.4 Gera a lista das PRÓXIMAS mensalidades futuras (a partir de onde $mes_iterator parou)
    $futuro_iter = clone $mes_iterator;
    $acumulado_adiantamento = 0.0;
    for ($i = 1; $i <= QTD_PROXIMAS_EXIBIR; $i++) {
        $ano_fut = (int)$futuro_iter->format('Y');
        $mes_fut = (int)$futuro_iter->format('n');
        $venc_fut = clone $futuro_iter;
        $venc_fut->setDate($ano_fut, $mes_fut, VENCIMENTO_DIA);

        $val_fut = calcularValorMes($valor_base_mensalidade, $ano_fut);
        $acumulado_adiantamento = round($acumulado_adiantamento + $val_fut, 2);

        $proximas_mensalidades[] = [
            'indice' => $i,
            'referente' => $futuro_iter->format('m/Y'),
            'referente_nome' => nomeMesCurto($mes_fut) . '/' . $ano_fut,
            'referente_iso' => $futuro_iter->format('Y-m-01'),
            'vencimento_pt' => $venc_fut->format('d/m/Y'),
            'valor' => $val_fut,
            'acumulado' => $acumulado_adiantamento,
            'reajustado' => ($ano_fut >= 2027)
        ];

        $futuro_iter->modify('+1 month');
    }

    $valor_total_a_pagar = $valor_total_mensalidades + $valor_total_multa + $valor_total_juros;

    if ($meses_em_aberto > 0) {
        $primeiro_mes_cobrado = $cobranca_detalhada[0];
        if ($meses_em_aberto > 1) {
            $ultimo_mes_cobrado = end($cobranca_detalhada);
            $referente_mes_pt = "De " . $primeiro_mes_cobrado['referente'] . " até " . $ultimo_mes_cobrado['referente'];
        } else {
            $referente_mes_pt = $primeiro_mes_cobrado['referente'];
        }
    } else {
        $referente_mes_pt = $ultima_referencia_paga_pt ?: 'Em Dia';
    }

    $data_vencimento_exibicao = $data_vencimento_mais_antigo
        ? $data_vencimento_mais_antigo
        : (isset($cobranca_detalhada[0]) ? $cobranca_detalhada[0]['vencimento'] : null);

    $dias_atraso_exibicao = $data_vencimento_mais_antigo ? $data_vencimento_mais_antigo->diff($hoje)->days : 0;

    $url_pix = "pagamento.php?sistema=" . urlencode($sistema)
        . "&valor=" . number_format($valor_total_a_pagar, 2, '.', '')
        . "&referente=" . urlencode($referente_final_aberto_iso)
        . "&meses=" . $meses_em_aberto;

    $valor_mensalidade_reajustada = round($valor_base_mensalidade * 1.14, 2);
    $ano_atual = (int)$hoje->format('Y');

    $conn->close();

} catch (Exception $e) {
    die('<div style="padding: 20px; color: red;">Erro na consulta ao banco de dados: ' . htmlspecialchars($e->getMessage()) . '</div>');
}

function registrarAcessoLog(string $motel_name, string $system_param) {
    $timestamp = date('Y-m-d H:i:s');
    $log_message = sprintf(
        "[%s] ACESSO: %s (sistema=%s)\n",
        $timestamp,
        $motel_name,
        $system_param
    );
    $log_file = 'log_mensalidade.txt';
    @file_put_contents($log_file, $log_message, FILE_APPEND | LOCK_EX);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mensalidade - <?= htmlspecialchars($nome_motel ?: ucfirst($sistema)) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f1f5f9;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        }
        .card-mensalidade {
            max-width: 580px;
            margin: 36px auto;
            border: 0;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.10);
        }
        .header-title {
            background: linear-gradient(135deg, #0f172a, #1e293b);
            color: white;
            padding: 22px 20px;
            text-align: center;
            border-bottom: 4px solid #dc2626;
        }
        .header-title.em-dia {
            border-bottom-color: #16a34a;
        }
        .valor-total {
            font-size: 2.35rem;
            font-weight: 800;
            color: #16a34a;
            letter-spacing: -0.5px;
        }
        .atraso-alert {
            animation: fadeInOut 1.5s infinite alternate;
        }
        @keyframes fadeInOut {
            0% { opacity: 0.78; }
            100% { opacity: 1; }
        }
        .parcela-futura {
            transition: background-color 0.18s ease, border-color 0.18s ease;
            cursor: pointer;
        }
        .parcela-futura.selecionada {
            background-color: #f0fdf4 !important;
            border-left: 4px solid #16a34a !important;
        }
        .btn-qtd {
            min-width: 82px;
            font-weight: 600;
        }
    </style>
</head>
<body>

<div class="container pb-5">
    <div class="card card-mensalidade">

        <div class="header-title <?= $meses_em_aberto === 0 ? 'em-dia' : '' ?>">
            <h3 class="mb-1 fw-bold">
                <?= $meses_em_aberto === 0 ? 'Mensalidades do Sistema' : 'Cobrança de Mensalidade' ?>
            </h3>
            <p class="mb-0 opacity-75"><?= htmlspecialchars($nome_motel ?: ucfirst($sistema)) ?></p>
        </div>

        <div class="card-body p-4">

            <?php if ($ano_atual < 2027): ?>
                <!-- Comunicado de Reajuste 2027 -->
                <div class="alert alert-primary d-flex align-items-start gap-3 shadow-sm mb-4" role="alert" style="background-color: #eff6ff; border: 1px solid #bfdbfe; border-left: 5px solid #2563eb; border-radius: 10px;">
                    <div style="font-size: 1.7rem; line-height: 1;">📢</div>
                    <div>
                        <h6 class="fw-bold mb-1" style="color: #1e40af;">Aviso de Reajuste de Mensalidade</h6>
                        <p class="mb-2 text-dark" style="font-size: 0.9rem;">
                            A partir do vencimento de <strong>Janeiro de 2027</strong> a mensalidade passa para o novo valor:
                        </p>
                        <div class="p-2 rounded bg-white border d-inline-block">
                            <span class="text-muted small">Valor atual:</span> <strong class="small">R$ <?= number_format($valor_base_mensalidade, 2, ',', '.') ?></strong>
                            <span class="mx-2 text-primary font-monospace">➔</span>
                            <span class="text-muted small">Novo valor (Jan/2027):</span> <strong class="text-success small">R$ <?= number_format($valor_mensalidade_reajustada, 2, ',', '.') ?></strong>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($meses_em_aberto === 0): ?>
                <!-- ===================== ESTADO: MENSALIDADE EM DIA ===================== -->
                <div class="alert alert-success d-flex align-items-center gap-3 mb-4 shadow-sm" role="alert" style="border-radius: 10px; border-left: 5px solid #16a34a;">
                    <div style="font-size: 1.9rem; line-height: 1;">✅</div>
                    <div>
                        <div class="fw-bold fs-6">Mensalidade em Dia!</div>
                        <div class="small text-dark">
                            Não há débitos vencidos no momento.
                            <?php if ($ultima_referencia_paga_pt): ?>
                                Quitado até <strong><?= htmlspecialchars($ultima_referencia_paga_pt) ?></strong>.
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Próximas Mensalidades + Opção de Adiantamento -->
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="fw-bold mb-0 text-dark">📅 Próximas Mensalidades</h6>
                    <span class="badge bg-light text-secondary border">Adiantamento opcional</span>
                </div>
                <p class="text-muted small mb-3">
                    Você pode acompanhar os próximos vencimentos abaixo e, se preferir, <strong>adiantar</strong> uma ou mais mensalidades sem juros pelo PIX.
                </p>

                <!-- Seletor rápido de quantidade de meses para adiantar -->
                <div class="mb-3">
                    <label class="form-label small fw-semibold text-secondary mb-2">Quantas parcelas deseja adiantar?</label>
                    <div class="d-flex flex-wrap gap-2" id="seletorQtdMeses">
                        <?php foreach ([1, 2, 3, 6] as $opt): ?>
                            <?php if ($opt <= count($proximas_mensalidades)): ?>
                                <button type="button"
                                        class="btn btn-sm btn-qtd <?= $opt === 1 ? 'btn-success' : 'btn-outline-secondary' ?>"
                                        data-qtd="<?= $opt ?>">
                                    <?= $opt === 1 ? '1 mês' : "{$opt} meses" ?>
                                </button>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Lista das próximas 6 mensalidades (clicável para escolher até qual mês adiantar) -->
                <ul class="list-group mb-4 shadow-sm" id="listaProximas">
                    <?php foreach ($proximas_mensalidades as $prox): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center parcela-futura <?= $prox['indice'] === 1 ? 'selecionada' : '' ?>"
                            data-indice="<?= $prox['indice'] ?>"
                            title="Clique para selecionar o adiantamento até <?= htmlspecialchars($prox['referente_nome']) ?>">
                            <div>
                                <div class="fw-bold text-dark">
                                    <?= htmlspecialchars($prox['referente_nome']) ?>
                                    <?php if ($prox['indice'] === 1): ?>
                                        <span class="badge bg-primary ms-1">Próxima</span>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border ms-1">Futura</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-muted">Vencimento: <?= htmlspecialchars($prox['vencimento_pt']) ?></div>
                            </div>
                            <div class="text-end">
                                <div class="fw-bold text-dark">R$ <?= number_format($prox['valor'], 2, ',', '.') ?></div>
                                <div class="small text-success fw-semibold tag-incluida <?= $prox['indice'] === 1 ? '' : 'd-none' ?>">✓ Incluída</div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <!-- Box de resumo do adiantamento selecionado -->
                <?php $primeira_prox = $proximas_mensalidades[0]; ?>
                <div class="text-center mb-3 p-3 rounded" style="background-color: #f0fdf4; border: 1px solid #bbf7d0;">
                    <p class="mb-1 text-muted small fw-semibold" id="resumoAdiantamentoLabel">
                        ADIANTAR 1 MENSALIDADE (<?= htmlspecialchars($primeira_prox['referente_nome']) ?>)
                    </p>
                    <div class="valor-total" id="valorTotalAdiantamento">
                        R$ <?= number_format($primeira_prox['valor'], 2, ',', '.') ?>
                    </div>
                    <div class="small text-muted">Sem juros e sem multa • Quitação automática via PIX</div>
                </div>

                <a id="btnAdiantarPix"
                   href="pagamento.php?sistema=<?= urlencode($sistema) ?>&valor=<?= number_format($primeira_prox['valor'], 2, '.', '') ?>&referente=<?= urlencode($primeira_prox['referente_iso']) ?>&meses=1"
                   class="btn btn-success btn-lg w-100 py-3 fw-bold shadow-sm">
                    ADIANTAR COM PIX
                </a>
                <p class="text-center mt-2 mb-4 text-muted small">
                    O adiantamento é opcional. Após confirmado o PIX, o sistema atualiza automaticamente.
                </p>

            <?php else: ?>
                <!-- ===================== ESTADO: MENSALIDADE(S) EM ABERTO ===================== -->
                <h5 class="text-center mb-4 text-primary">
                    Período de Referência:
                    <span class="badge bg-primary"><?= htmlspecialchars($referente_mes_pt) ?></span>
                </h5>

                <?php if ($meses_em_aberto > 1): ?>
                    <div class="alert alert-warning text-center" role="alert">
                        <strong>Aviso:</strong> Este pagamento consolida <strong><?= $meses_em_aberto ?> mensalidade(s)</strong> (incluindo as atrasadas).
                    </div>
                <?php endif; ?>

                <?php if ($dias_atraso_exibicao > 0): ?>
                    <div class="alert alert-danger text-center atraso-alert" role="alert">
                        <strong>ATENÇÃO:</strong> A mensalidade mais antiga está com <strong><?= $dias_atraso_exibicao ?> dia(s) de atraso</strong>.
                    </div>
                <?php endif; ?>

                <h6 class="mt-3 mb-2 text-muted text-center">Resumo da Cobrança</h6>
                <ul class="list-group list-group-flush mb-4 border rounded">
                    <?php if ($meses_em_aberto == 1): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Mensalidade Base Ref. <?= htmlspecialchars($cobranca_detalhada[0]['referente']) ?>
                            <span class="fw-bold">R$ <?= number_format($cobranca_detalhada[0]['valor_base'] - ($has_fiscal ? 100.00 : 0), 2, ',', '.') ?></span>
                        </li>
                    <?php else: ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Mensalidades Base (<?= $meses_em_aberto ?> parcelas)
                            <span class="fw-bold">R$ <?= number_format($valor_total_mensalidades - ($has_fiscal ? 100.00 * $meses_em_aberto : 0), 2, ',', '.') ?></span>
                        </li>
                    <?php endif; ?>
                    <?php if ($has_fiscal): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center text-success bg-light-subtle">
                            Adicional Módulo Fiscal (<?= $meses_em_aberto ?> x R$ 100,00)
                            <span class="fw-bold">R$ <?= number_format(100.00 * $meses_em_aberto, 2, ',', '.') ?></span>
                        </li>
                    <?php endif; ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        Total de Multas (<?= (int)(MULTA_PERCENTUAL * 100) ?>% por parcela em atraso)
                        <span class="<?= $valor_total_multa > 0 ? 'text-danger fw-bold' : '' ?>">R$ <?= number_format($valor_total_multa, 2, ',', '.') ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        Total de Juros (0,2% ao dia por parcela em atraso)
                        <span class="<?= $valor_total_juros > 0 ? 'text-danger fw-bold' : '' ?>">R$ <?= number_format($valor_total_juros, 2, ',', '.') ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center bg-light">
                        <strong>Vencimento (Referência de Atraso)</strong>
                        <strong><?= $data_vencimento_exibicao ? $data_vencimento_exibicao->format('d/m/Y') : 'N/A' ?></strong>
                    </li>
                </ul>

                <?php if (count($cobranca_detalhada) > 1): ?>
                    <div class="accordion mb-4" id="accordionDetalhe">
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="headingOne">
                                <button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseOne" aria-expanded="false" aria-controls="collapseOne">
                                    Ver Detalhamento Mês a Mês (<?= count($cobranca_detalhada) ?> Parcelas)
                                </button>
                            </h2>
                            <div id="collapseOne" class="accordion-collapse collapse" aria-labelledby="headingOne" data-bs-parent="#accordionDetalhe">
                                <div class="accordion-body p-0">
                                    <ul class="list-group list-group-flush">
                                        <?php foreach ($cobranca_detalhada as $detalhe): ?>
                                            <li class="list-group-item small d-flex justify-content-between align-items-center">
                                                <div>
                                                    <span class="fw-bold"><?= htmlspecialchars($detalhe['referente']) ?>:</span>
                                                    R$ <?= number_format($detalhe['valor_base'], 2, ',', '.') ?>
                                                    <?php if ($detalhe['atraso_dias'] > 0): ?>
                                                        <span class="text-danger">(+ Multa <?= number_format($detalhe['multa'], 2, ',', '.') ?> + Juros <?= number_format($detalhe['juros'], 2, ',', '.') ?>)</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-end">
                                                    <span class="fw-bold text-primary">R$ <?= number_format($detalhe['total'], 2, ',', '.') ?></span>
                                                    <?php if ($detalhe['atraso_dias'] > 0): ?>
                                                        <span class="badge bg-danger ms-1"><?= $detalhe['atraso_dias'] ?>d</span>
                                                    <?php endif; ?>
                                                </div>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="text-center mb-4 p-3 rounded" style="background-color: #fdf3f5; border: 1px solid #f5c6cb;">
                    <p class="mb-1 text-muted small fw-semibold">VALOR TOTAL CONSOLIDADO A PAGAR</p>
                    <div class="valor-total">R$ <?= number_format($valor_total_a_pagar, 2, ',', '.') ?></div>
                </div>

                <a href="<?= htmlspecialchars($url_pix) ?>" class="btn btn-success btn-lg w-100 py-3 fw-bold shadow-sm" target="_self">
                    PAGAR COM PIX
                </a>
                <p class="text-center mt-2 mb-4 text-muted small">Você será redirecionado para a página de pagamento.</p>

                <!-- Acordeão Informativo das Próximas Mensalidades -->
                <div class="accordion mb-3" id="accordionProximas">
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingProx">
                            <button class="accordion-button collapsed py-2 small fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#collapseProx" aria-expanded="false" aria-controls="collapseProx">
                                📅 Ver Próximas Mensalidades (<?= count($proximas_mensalidades) ?> meses)
                            </button>
                        </h2>
                        <div id="collapseProx" class="accordion-collapse collapse" aria-labelledby="headingProx" data-bs-parent="#accordionProximas">
                            <div class="accordion-body p-0">
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($proximas_mensalidades as $prox): ?>
                                        <li class="list-group-item d-flex justify-content-between align-items-center small">
                                            <div>
                                                <strong><?= htmlspecialchars($prox['referente_nome']) ?></strong>
                                                <span class="text-muted ms-2">Venc. <?= htmlspecialchars($prox['vencimento_pt']) ?></span>
                                            </div>
                                            <span class="fw-bold">R$ <?= number_format($prox['valor'], 2, ',', '.') ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                                <div class="p-2 text-center text-muted small bg-light">
                                    Após quitar o débito atual, a opção de adiantar mensalidades futuras ficará liberada aqui.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Histórico dos Últimos Pagamentos Aprovados -->
            <?php if (!empty($historico_pagamentos)): ?>
                <div class="accordion mt-2" id="accordionHistorico">
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingHist">
                            <button class="accordion-button collapsed py-2 small fw-semibold text-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#collapseHist" aria-expanded="false" aria-controls="collapseHist">
                                🧾 Últimos Pagamentos Aprovados (<?= count($historico_pagamentos) ?>)
                            </button>
                        </h2>
                        <div id="collapseHist" class="accordion-collapse collapse" aria-labelledby="headingHist" data-bs-parent="#accordionHistorico">
                            <div class="accordion-body p-0">
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($historico_pagamentos as $h): ?>
                                        <li class="list-group-item d-flex justify-content-between align-items-center small">
                                            <div>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle me-2">Pago</span>
                                                <strong>Ref. <?= htmlspecialchars($h['referente_nome']) ?></strong>
                                                <?php if ($h['pago_em']): ?>
                                                    <span class="text-muted ms-1">(em <?= htmlspecialchars($h['pago_em']) ?>)</span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="fw-semibold text-dark">R$ <?= number_format($h['valor'], 2, ',', '.') ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($meses_em_aberto === 0 && !empty($proximas_mensalidades)): ?>
<script>
(function() {
    const sistema = <?= json_encode($sistema) ?>;
    const proximas = <?= json_encode($proximas_mensalidades) ?>;

    function formatarBRL(valor) {
        return 'R$ ' + Number(valor).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function selecionarQuantidade(qtd) {
        qtd = Math.max(1, Math.min(proximas.length, parseInt(qtd, 10) || 1));
        const primeira = proximas[0];
        const ultima = proximas[qtd - 1];

        // Atualiza botões de seleção rápida
        document.querySelectorAll('#seletorQtdMeses button[data-qtd]').forEach(btn => {
            const val = parseInt(btn.dataset.qtd, 10);
            if (val === qtd) {
                btn.classList.remove('btn-outline-secondary');
                btn.classList.add('btn-success');
            } else {
                btn.classList.remove('btn-success');
                btn.classList.add('btn-outline-secondary');
            }
        });

        // Destaca todas as parcelas incluídas em sequência (1 até qtd)
        document.querySelectorAll('#listaProximas .parcela-futura').forEach(item => {
            const idx = parseInt(item.dataset.indice, 10);
            const tag = item.querySelector('.tag-incluida');
            if (idx <= qtd) {
                item.classList.add('selecionada');
                if (tag) tag.classList.remove('d-none');
            } else {
                item.classList.remove('selecionada');
                if (tag) tag.classList.add('d-none');
            }
        });

        // Atualiza resumo e link de pagamento PIX
        const label = qtd === 1
            ? `ADIANTAR 1 MENSALIDADE (${primeira.referente_nome})`
            : `ADIANTAR ${qtd} MENSALIDADES (${primeira.referente_nome} até ${ultima.referente_nome})`;
        document.getElementById('resumoAdiantamentoLabel').textContent = label;
        document.getElementById('valorTotalAdiantamento').textContent = formatarBRL(ultima.acumulado);

        const url = `pagamento.php?sistema=${encodeURIComponent(sistema)}&valor=${ultima.acumulado.toFixed(2)}&referente=${encodeURIComponent(ultima.referente_iso)}&meses=${qtd}`;
        document.getElementById('btnAdiantarPix').setAttribute('href', url);
    }

    document.querySelectorAll('#seletorQtdMeses button[data-qtd]').forEach(btn => {
        btn.addEventListener('click', () => selecionarQuantidade(btn.dataset.qtd));
    });

    document.querySelectorAll('#listaProximas .parcela-futura').forEach(item => {
        item.addEventListener('click', () => selecionarQuantidade(item.dataset.indice));
    });
})();
</script>
<?php endif; ?>
</body>
</html>
