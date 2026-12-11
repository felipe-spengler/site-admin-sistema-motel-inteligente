<?php
date_default_timezone_set('America/Sao_Paulo');

function formatarDataDre($data, $horaInicial = true) {
    $hora = $horaInicial ? '00:00:00' : '23:59:59';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
        return $data . ' ' . $hora;
    }
    $partes = explode('/', $data);
    if (count($partes) === 3) {
        return sprintf('%04d-%02d-%02d %s', (int)$partes[2], (int)$partes[1], (int)$partes[0], $hora);
    }
    return date('Y-m-d') . ' ' . $hora;
}

$selectedPeriod = $_POST["period"] ?? $_GET["period"] ?? 'this_month';
$selectedMonth = $_POST["mes"] ?? $_GET["mes"] ?? date('Y-m');
$customIniRaw = $_POST["data_inicio"] ?? $_GET["data_inicio"] ?? '';
$customFimRaw = $_POST["data_fim"] ?? $_GET["data_fim"] ?? '';

switch ($selectedPeriod) {
    case "month":
        if (preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $dataInicio = $selectedMonth . '-01 00:00:00';
            $dataFim = ($selectedMonth === date('Y-m'))
                ? date('Y-m-d') . ' 23:59:59'
                : date('Y-m-t', strtotime($selectedMonth . '-01')) . ' 23:59:59';
        } else {
            $dataInicio = date('Y-m-01') . ' 00:00:00';
            $dataFim = date('Y-m-d') . ' 23:59:59';
        }
        break;
    case "last_month":
        $dataInicio = date('Y-m-01', strtotime('-1 month')) . ' 00:00:00';
        $dataFim = date('Y-m-t', strtotime('-1 month')) . ' 23:59:59';
        break;
    case "last_quarter":
        $dataInicio = date('Y-m-01', strtotime('-2 months')) . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "last_semester":
        $dataInicio = date('Y-m-01', strtotime('-5 months')) . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "this_year":
        $dataInicio = date('Y-01-01') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "last_year":
        $dataInicio = date('Y-01-01', strtotime('-1 year')) . ' 00:00:00';
        $dataFim = date('Y-12-31', strtotime('-1 year')) . ' 23:59:59';
        break;
    case "custom":
        if (!empty($customIniRaw) && !empty($customFimRaw)) {
            $dataInicio = formatarDataDre($customIniRaw, true);
            $dataFim = formatarDataDre($customFimRaw, false);
        } else {
            $dataInicio = date('Y-m-01') . ' 00:00:00';
            $dataFim = date('Y-m-d') . ' 23:59:59';
        }
        break;
    case "this_month":
    default:
        $selectedPeriod = 'this_month';
        $dataInicio = date('Y-m-01') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
}

$nomesMesesPt = [
    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
    5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'
];
$opcoesMeses = [];

include 'verificar_acesso.php';
if (!isset($_COOKIE["usuario_filial"])) {
    header("Location: index.php");
    exit();
}

$filial = $_COOKIE["usuario_filial"];

switch ($filial) {
    case "abelardo":
        include 'conexaoAbelardo.php';
        break;
    case "toledo":
        include 'conexao2.php';
        break;
    case "xanxere":
        include 'conexaoXanxere.php';
        break;
    case "venus":
        include 'conexaoVenus.php';
        break;
    default:
        die("Filial inválida.");
}

$conexao = conectarAoBanco();
$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conexao, $paginaAtual);
verificarCargoUsuario(['admin', 'gerente']);

if ($conexao === null) {
    die("Erro na conexão com o banco de dados.");
}

// Carrega apenas os meses que realmente possuem caixas registrados no banco desta unidade
$resMesesDisp = @$conexao->query("SELECT DISTINCT DATE_FORMAT(horaabre, '%Y-%m') AS ym FROM caixa WHERE horaabre IS NOT NULL ORDER BY ym DESC");
if ($resMesesDisp) {
    while ($rm = $resMesesDisp->fetch_assoc()) {
        $ym = $rm['ym'] ?? '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
            $mesNum = (int)$m[2];
            if (isset($nomesMesesPt[$mesNum])) {
                $opcoesMeses[$ym] = $nomesMesesPt[$mesNum] . ' / ' . $m[1];
            }
        }
    }
    $resMesesDisp->free();
}
if (empty($opcoesMeses)) {
    $opcoesMeses[date('Y-m')] = $nomesMesesPt[(int)date('n')] . ' / ' . date('Y');
}

function obterIdCaixa($conexao, $dataInicio, $dataFim) {
    $stmt = $conexao->prepare("SELECT id FROM caixa WHERE horaabre >= ? AND horaabre <= ?");
    if (!$stmt) return [];
    $stmt->bind_param("ss", $dataInicio, $dataFim);
    $stmt->execute();
    $res = $stmt->get_result();
    $ids = [];
    while ($row = $res->fetch_assoc()) {
        $ids[] = (int)$row['id'];
    }
    $stmt->close();
    return $ids;
}

function obterFaturamentoMes($conexao, $idCaixas) {
    if (empty($idCaixas)) return 0.0;
    $ids = implode(",", $idCaixas);

    $somaLoc = 0.0;
    $resLoc = $conexao->query("SELECT COALESCE(SUM(pagodinheiro + pagopix + pagocartao), 0) AS soma FROM registralocado WHERE idcaixaatual IN ($ids)");
    if ($resLoc && $rowLoc = $resLoc->fetch_assoc()) {
        $somaLoc = (float)$rowLoc['soma'];
    }

    $somaAv = 0.0;
    $resAv = @$conexao->query("SELECT COALESCE(SUM(valortotal), 0) AS soma FROM vendas_avulsas WHERE idcaixa IN ($ids) AND tipo != 'adiantamento'");
    if ($resAv && $rowAv = $resAv->fetch_assoc()) {
        $somaAv = (float)$rowAv['soma'];
    }

    return $somaLoc + $somaAv;
}

function diferencaDias($dataInicio, $dataFim) {
    $inicio = new DateTime($dataInicio);
    $fim = new DateTime($dataFim);
    return (int)$fim->diff($inicio)->days;
}

function calcularNumeroDias($dataInicio, $dataFim) {
    $diferencaSegundos = strtotime($dataFim) - strtotime($dataInicio);
    return max(1, (int)round($diferencaSegundos / 86400));
}

function obterTotalLocacoes($conexao, $idCaixas) {
    if (empty($idCaixas)) return 0;
    $ids = implode(",", $idCaixas);
    $res = $conexao->query("SELECT COUNT(*) AS totalLocacoes FROM registralocado WHERE idcaixaatual IN ($ids)");
    if ($res && $row = $res->fetch_assoc()) {
        return (int)($row['totalLocacoes'] ?? 0);
    }
    return 0;
}

function calcularDescontoAcrescimo($conexao, $idCaixas) {
    if (empty($idCaixas)) return ["descontos" => 0.0, "acrescimos" => 0.0];
    $ids = implode(',', $idCaixas);
    $sql = "SELECT j.tipo, j.valor FROM justificativa j JOIN registralocado r ON j.idlocacao = r.idlocacao WHERE r.idcaixaatual IN ($ids)";
    $resultado = @$conexao->query($sql);
    $descontos = 0.0;
    $acrescimos = 0.0;
    if ($resultado) {
        while ($row = $resultado->fetch_assoc()) {
            $tipo = $row['tipo'] ?? '';
            $valor = (float)($row['valor'] ?? 0);
            if ($tipo === 'desconto') $descontos += $valor;
            elseif ($tipo === 'acrescimo') $acrescimos += $valor;
        }
    }
    return ["descontos" => $descontos, "acrescimos" => $acrescimos];
}

function calcularMedias($conexao, $idCaixas) {
    $vazio = [
        "mediaValorConsumo" => 0.0, "mediaValorQuarto" => 0.0, "ticketMedioLocacoes" => 0.0,
        "somaDinheiro" => 0.0, "somaCartao" => 0.0, "somaPix" => 0.0,
        "somaValorConsumo" => 0.0, "somaConsumoSuites" => 0.0, "somaAvulsas" => 0.0,
        "somaValorQuarto" => 0.0, "numRegistros" => 0,
        "somaCartaoCredito" => 0.0, "somaCartaoDebito" => 0.0, "faturamentoTotal" => 0.0
    ];
    if (empty($idCaixas)) return $vazio;

    $ids = implode(",", $idCaixas);
    $somaAvulsasConsumo = 0.0; $somaAvulsasDinheiro = 0.0; $somaAvulsasPix = 0.0;
    $somaAvulsasCartao = 0.0; $somaAvulsasCredito = 0.0; $somaAvulsasDebito = 0.0;

    $resAv = @$conexao->query("SELECT formapagamento, tipo, SUM(valortotal) AS total FROM vendas_avulsas WHERE idcaixa IN ($ids) AND tipo != 'adiantamento' GROUP BY formapagamento, tipo");
    if ($resAv) {
        while ($rowAv = $resAv->fetch_assoc()) {
            $total = (float)$rowAv['total'];
            $pgto = strtolower(trim((string)$rowAv['formapagamento']));
            $somaAvulsasConsumo += $total;
            if ($pgto === 'dinheiro') $somaAvulsasDinheiro += $total;
            elseif ($pgto === 'pix') $somaAvulsasPix += $total;
            elseif ($pgto === 'credito') { $somaAvulsasCartao += $total; $somaAvulsasCredito += $total; }
            elseif ($pgto === 'debito') { $somaAvulsasCartao += $total; $somaAvulsasDebito += $total; }
            else $somaAvulsasCartao += $total;
        }
    }

    $consulta = "
        SELECT
            COALESCE(SUM(r.valorconsumo), 0) AS somaValorConsumo,
            COALESCE(SUM(r.valorquarto), 0) AS somaValorQuarto,
            COALESCE(SUM(r.pagodinheiro), 0) AS somaDinheiro,
            COALESCE(SUM(r.pagocartao), 0) AS somaCartao,
            COALESCE(SUM(r.pagopix), 0) AS somaPix,
            COUNT(DISTINCT r.idlocacao) AS numRegistros,
            (SELECT COALESCE(SUM(vc.valorcredito), 0) FROM valorcartao vc JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao WHERE r2.idcaixaatual IN ($ids)) AS somaCartaoCredito,
            (SELECT COALESCE(SUM(vc.valordebito), 0) FROM valorcartao vc JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao WHERE r2.idcaixaatual IN ($ids)) AS somaCartaoDebito
        FROM registralocado r
        JOIN caixa c ON r.idcaixaatual = c.id
        WHERE r.idcaixaatual IN ($ids)
    ";
    $res = $conexao->query($consulta);
    if (!$res) return $vazio;
    $row = $res->fetch_assoc();

    $numReg = (int)($row['numRegistros'] ?? 0);
    $somaConsSuites = (float)($row['somaValorConsumo'] ?? 0);
    $somaQuarto = (float)($row['somaValorQuarto'] ?? 0);
    $somaConsTotal = $somaConsSuites + $somaAvulsasConsumo;
    $faturamentoTotal = $somaConsTotal + $somaQuarto;

    return [
        "mediaValorConsumo" => $numReg > 0 ? $somaConsTotal / $numReg : 0.0,
        "mediaValorQuarto" => $numReg > 0 ? $somaQuarto / $numReg : 0.0,
        "ticketMedioLocacoes" => $numReg > 0 ? $faturamentoTotal / $numReg : 0.0,
        "somaDinheiro" => (float)($row['somaDinheiro'] ?? 0) + $somaAvulsasDinheiro,
        "somaCartao" => (float)($row['somaCartao'] ?? 0) + $somaAvulsasCartao,
        "somaPix" => (float)($row['somaPix'] ?? 0) + $somaAvulsasPix,
        "somaValorConsumo" => $somaConsTotal,
        "somaConsumoSuites" => $somaConsSuites,
        "somaAvulsas" => $somaAvulsasConsumo,
        "somaValorQuarto" => $somaQuarto,
        "numRegistros" => $numReg,
        "somaCartaoCredito" => (float)($row['somaCartaoCredito'] ?? 0) + $somaAvulsasCredito,
        "somaCartaoDebito" => (float)($row['somaCartaoDebito'] ?? 0) + $somaAvulsasDebito,
        "faturamentoTotal" => $faturamentoTotal
    ];
}

$idCaixas = obterIdCaixa($conexao, $dataInicio, $dataFim);
$numLocacoes = obterTotalLocacoes($conexao, $idCaixas);
$valorAcresDesc = calcularDescontoAcrescimo($conexao, $idCaixas);
$diferencaDias = diferencaDias($dataInicio, $dataFim);
$numDias = calcularNumeroDias($dataInicio, $dataFim);
$medias = calcularMedias($conexao, $idCaixas);
$faturamentoAtual = $medias["faturamentoTotal"];
$faturamentoMes = obterFaturamentoMes($conexao, $idCaixas);
$divisorDias = max(1, $numDias);
$mediaLocacoes = $numLocacoes / $divisorDias;
$mediaFaturamento = $faturamentoMes / $divisorDias;

// Previsão de fechamento (quando visualizando o mês corrente)
$isMesAtual = ($selectedPeriod === 'this_month') || ($selectedPeriod === 'month' && $selectedMonth === date('Y-m'));
$diaAtualMes = max(1, (int)date('j'));
$diasNoMesAtual = max(1, (int)date('t'));
$pctMesAtual = min(100, (int)round(($diaAtualMes / $diasNoMesAtual) * 100));
$previsaoFaturamento = $isMesAtual ? (($faturamentoMes / $diaAtualMes) * $diasNoMesAtual) : 0.0;
$previsaoLocacoes = $isMesAtual ? (($numLocacoes / $diaAtualMes) * $diasNoMesAtual) : 0.0;

$dataInicioFmt = date('d/m/Y', strtotime($dataInicio));
$dataFimFmt = date('d/m/Y', strtotime($dataFim));
$dataInicioIso = date('Y-m-d', strtotime($dataInicio));
$dataFimIso = date('Y-m-d', strtotime($dataFim));

// Percentuais de composição e recebimentos
$baseReceita = max(0.01, $medias["somaValorQuarto"] + $medias["somaValorConsumo"]);
$pctQuarto = ($medias["somaValorQuarto"] / $baseReceita) * 100;
$pctConsumo = ($medias["somaValorConsumo"] / $baseReceita) * 100;

$basePagto = max(0.01, $medias["somaDinheiro"] + $medias["somaPix"] + $medias["somaCartao"]);
$pctDin = ($medias["somaDinheiro"] / $basePagto) * 100;
$pctPix = ($medias["somaPix"] / $basePagto) * 100;
$pctCartao = ($medias["somaCartao"] / $basePagto) * 100;

$conexao->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Demonstrativo de Resultado (DRE) - Motel Inteligente</title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-page: #f4f7fb;
            --card-bg: #ffffff;
            --card-border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --primary: #2563eb;
            --emerald: #059669;
            --purple: #7c3aed;
            --amber: #d97706;
            --cyan: #0891b2;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
        }
        .page-hero {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            border-radius: 16px;
            padding: 20px 24px;
            box-shadow: 0 12px 28px -12px rgba(15, 23, 42, 0.35);
        }
        .glass-panel {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 15px 18px;
            box-shadow: 0 6px 18px -10px rgba(15, 23, 42, 0.08);
        }
        .period-chip {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
            font-weight: 600;
            font-size: 0.8rem;
            border-radius: 999px;
            padding: 6px 14px;
            transition: all 0.15s ease;
        }
        .period-chip:hover { background: #e2e8f0; color: #0f172a; }
        .period-chip.active { background: #0f172a; border-color: #0f172a; color: #fff; }
        .revenue-banner {
            background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 55%, #0284c7 100%);
            color: #fff;
            border-radius: 16px;
            padding: 22px 24px;
            box-shadow: 0 14px 30px -12px rgba(37, 99, 235, 0.45);
        }
        .kpi-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 14px 16px;
            height: 100%;
            box-shadow: 0 6px 16px -10px rgba(15, 23, 42, 0.07);
            border-left-width: 4px;
        }
        .kpi-label {
            font-size: 0.7rem;
            color: var(--text-muted);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 3px;
        }
        .kpi-value {
            font-size: 1.38rem;
            font-weight: 800;
            color: var(--text-main);
            line-height: 1.2;
        }
        .dre-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 20px -12px rgba(15, 23, 42, 0.1);
            height: 100%;
        }
        .dre-card-header {
            padding: 14px 18px;
            background: #f8fafc;
            border-bottom: 1px solid var(--card-border);
            font-weight: 700;
            font-size: 0.92rem;
            color: #0f172a;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .dre-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 11px 18px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.92rem;
        }
        .dre-row:last-child { border-bottom: none; }
        .dre-row.sub {
            padding: 8px 18px 8px 34px;
            background: #fafcff;
            font-size: 0.85rem;
            color: #475569;
        }
        .dre-row.highlight {
            background: #f1f5f9;
            font-weight: 700;
        }
        .mini-bar {
            height: 6px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
            margin-top: 5px;
        }
        .mini-bar > div { height: 100%; border-radius: 999px; }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
        }
    </style>
</head>
<body>

<div class="container-xl py-3" style="max-width: 1120px;">
    <!-- Hero -->
    <div class="page-hero mb-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <i class="bi bi-file-earmark-bar-graph-fill fs-4 text-info"></i>
                <h4 class="mb-0 fw-bold">Demonstrativo de Resultado (DRE)</h4>
            </div>
            <div class="small text-white-50">
                Unidade <strong class="text-white"><?= htmlspecialchars(ucfirst($filial)) ?></strong>
                &nbsp;•&nbsp; Período: <strong class="text-white" id="lblPeriodoTopo"><?= $dataInicioFmt ?> a <?= $dataFimFmt ?></strong>
            </div>
        </div>
        <div class="d-flex gap-2 no-print">
            <button type="button" class="btn btn-light btn-sm fw-semibold" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> Imprimir / PDF
            </button>
        </div>
    </div>

    <!-- Filtros Gerenciais (100% AJAX) -->
    <div class="glass-panel mb-3 no-print">
        <form id="formDre" method="post" action="Dre.php">
            <input type="hidden" name="period" id="inpPeriod" value="<?= htmlspecialchars($selectedPeriod) ?>">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                <div class="d-flex flex-wrap gap-2" id="dreChips">
                    <button type="button" class="period-chip <?= $selectedPeriod === 'this_month' ? 'active' : '' ?>" data-period="this_month">Este Mês</button>
                    <button type="button" class="period-chip <?= $selectedPeriod === 'last_month' ? 'active' : '' ?>" data-period="last_month">Mês Passado</button>
                    <button type="button" class="period-chip <?= $selectedPeriod === 'last_quarter' ? 'active' : '' ?>" data-period="last_quarter">Último Trimestre</button>
                    <button type="button" class="period-chip <?= $selectedPeriod === 'last_semester' ? 'active' : '' ?>" data-period="last_semester">Último Semestre</button>
                    <button type="button" class="period-chip <?= $selectedPeriod === 'this_year' ? 'active' : '' ?>" data-period="this_year">Este Ano</button>
                    <button type="button" class="period-chip <?= $selectedPeriod === 'last_year' ? 'active' : '' ?>" data-period="last_year">Ano Passado</button>
                </div>
            </div>

            <div class="row g-2 align-items-end">
                <div class="col-12 col-md-5">
                    <label for="selMesDre" class="form-label small fw-bold text-muted mb-1">
                        <i class="bi bi-calendar-month me-1"></i> Escolher Mês Específico
                    </label>
                    <select id="selMesDre" name="mes" class="form-select form-select-sm fw-semibold">
                        <option value="">Selecione um mês fechado...</option>
                        <?php foreach ($opcoesMeses as $valM => $lblM): ?>
                            <option value="<?= htmlspecialchars($valM) ?>" <?= ($selectedPeriod === 'month' && $selectedMonth === $valM) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($lblM) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-7">
                    <label class="form-label small fw-bold text-muted mb-1">
                        <i class="bi bi-calendar-range me-1"></i> Período Personalizado
                    </label>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <input type="date" id="data_inicio" name="data_inicio" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($dataInicioIso) ?>">
                        <span class="small text-muted fw-semibold">até</span>
                        <input type="date" id="data_fim" name="data_fim" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($dataFimIso) ?>">
                        <button type="submit" id="btnAplicarDre" class="btn btn-primary btn-sm fw-semibold px-3">
                            <i class="bi bi-search me-1"></i> Aplicar
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <!-- Conteúdo dinâmico atualizado via AJAX -->
    <div id="dre-ajax-area" style="transition: opacity 0.2s ease;" data-periodo-fmt="<?= $dataInicioFmt ?> a <?= $dataFimFmt ?>" data-ini-iso="<?= $dataInicioIso ?>" data-fim-iso="<?= $dataFimIso ?>">

        <!-- Banner Faturamento Total -->
        <div class="revenue-banner mb-3">
            <div class="row align-items-center g-3">
                <div class="col-12 col-md-7">
                    <div class="text-uppercase fw-bold small opacity-75">Faturamento Total no Período (<?= $numDias ?> <?= $numDias === 1 ? 'dia' : 'dias' ?>)</div>
                    <div class="display-5 fw-bold my-1">R$ <?= number_format($faturamentoMes, 2, ',', '.') ?></div>
                    <div class="small opacity-75">Recebimentos em caixa (hospedagens, consumo, vendas avulsas e ajustes) • <?= count($idCaixas) ?> caixa(s)</div>
                </div>
                <div class="col-12 col-md-5 border-top border-md-0 pt-2 pt-md-0" style="border-color: rgba(255,255,255,0.2) !important;">
                    <div class="d-flex justify-content-md-end gap-4">
                        <div>
                            <div class="small opacity-75">Hospedagens (<?= number_format($pctQuarto, 1, ',', '.') ?>%)</div>
                            <div class="fs-5 fw-bold">R$ <?= number_format($medias["somaValorQuarto"], 2, ',', '.') ?></div>
                        </div>
                        <div>
                            <div class="small opacity-75">Consumo Total (<?= number_format($pctConsumo, 1, ',', '.') ?>%)</div>
                            <div class="fs-5 fw-bold">R$ <?= number_format($medias["somaValorConsumo"], 2, ',', '.') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($isMesAtual): ?>
        <!-- Projeção / Previsão de Fechamento do Mês (vinda do antigo Painel de Caixa) -->
        <div class="glass-panel mb-3" style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); border-color: #1e293b; color: #fff;">
            <div class="row align-items-center g-3">
                <div class="col-12 col-md-4">
                    <div class="text-uppercase fw-bold" style="font-size:0.68rem;letter-spacing:0.6px;color:#94a3b8;">
                        <i class="bi bi-graph-up-arrow text-info me-1"></i>Previsão de Faturamento
                    </div>
                    <div class="fs-3 fw-bold text-white mt-1">R$ <?= number_format($previsaoFaturamento, 2, ',', '.') ?></div>
                    <div class="small text-white-50">Projeção para <?= $diasNoMesAtual ?> dias no ritmo atual</div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="text-uppercase fw-bold" style="font-size:0.68rem;letter-spacing:0.6px;color:#94a3b8;">
                        <i class="bi bi-door-closed text-info me-1"></i>Prev. Hospedagens
                    </div>
                    <div class="fs-3 fw-bold text-info mt-1"><?= number_format($previsaoLocacoes, 0, ',', '.') ?></div>
                    <div class="small text-white-50">Estimativa até o fim do mês</div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="d-flex justify-content-between align-items-center small mb-1">
                        <span class="text-white-50">Avanço do mês</span>
                        <span class="fw-bold text-white">Dia <?= $diaAtualMes ?>/<?= $diasNoMesAtual ?> (<?= $pctMesAtual ?>%)</span>
                    </div>
                    <div style="height:8px;border-radius:999px;background:rgba(255,255,255,0.14);overflow:hidden;">
                        <div style="height:100%;width:<?= $pctMesAtual ?>%;border-radius:999px;background:linear-gradient(90deg,#3b82f6,#10b981);"></div>
                    </div>
                    <div class="small text-white-50 mt-2">Média de consumo: <strong class="text-white">R$ <?= number_format($medias["mediaValorConsumo"], 2, ',', '.') ?></strong></div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- 4 KPIs -->
        <div class="row g-2 g-md-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--primary);">
                    <div class="kpi-label">Hospedagens</div>
                    <div class="kpi-value text-primary"><?= number_format($numLocacoes, 0, ',', '.') ?></div>
                    <div class="small text-muted">Média <?= number_format($mediaLocacoes, 1, ',', '.') ?> / dia</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--emerald);">
                    <div class="kpi-label">Ticket Médio</div>
                    <div class="kpi-value text-success">R$ <?= number_format($medias["ticketMedioLocacoes"], 2, ',', '.') ?></div>
                    <div class="small text-muted">Quarto: R$ <?= number_format($medias["mediaValorQuarto"], 2, ',', '.') ?></div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--cyan);">
                    <div class="kpi-label">Média Diária</div>
                    <div class="kpi-value" style="color: var(--cyan);">R$ <?= number_format($mediaFaturamento, 2, ',', '.') ?></div>
                    <div class="small text-muted">Base de <?= $numDias ?> dia(s)</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--amber);">
                    <div class="kpi-label">Ajustes (Desc / Acrésc)</div>
                    <?php $saldoAjuste = $valorAcresDesc["acrescimos"] - $valorAcresDesc["descontos"]; ?>
                    <div class="kpi-value <?= $saldoAjuste < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= $saldoAjuste >= 0 ? '+' : '-' ?> R$ <?= number_format(abs($saldoAjuste), 2, ',', '.') ?>
                    </div>
                    <div class="small text-muted">-<?= number_format($valorAcresDesc["descontos"], 2, ',', '.') ?> / +<?= number_format($valorAcresDesc["acrescimos"], 2, ',', '.') ?></div>
                </div>
            </div>
        </div>

        <!-- 2 Cards Detalhados -->
        <div class="row g-3">
            <!-- Composição de Vendas -->
            <div class="col-12 col-lg-6">
                <div class="dre-card">
                    <div class="dre-card-header">
                        <span><i class="bi bi-layers-fill text-primary me-2"></i>Composição da Receita</span>
                        <span class="badge rounded-pill bg-primary-subtle text-primary"><?= $numDias ?> dias</span>
                    </div>
                    <div>
                        <div class="dre-row">
                            <div class="w-100">
                                <div class="d-flex justify-content-between">
                                    <span><strong>Valor Hospedagem</strong> <small class="text-muted">(<?= number_format($pctQuarto, 1, ',', '.') ?>%)</small></span>
                                    <span class="fw-bold">R$ <?= number_format($medias["somaValorQuarto"], 2, ',', '.') ?></span>
                                </div>
                                <div class="mini-bar"><div style="width: <?= min(100, $pctQuarto) ?>%; background: var(--primary);"></div></div>
                            </div>
                        </div>
                        <div class="dre-row">
                            <div class="w-100">
                                <div class="d-flex justify-content-between">
                                    <span><strong>Consumo Total</strong> <small class="text-muted">(<?= number_format($pctConsumo, 1, ',', '.') ?>%)</small></span>
                                    <span class="fw-bold">R$ <?= number_format($medias["somaValorConsumo"], 2, ',', '.') ?></span>
                                </div>
                                <div class="mini-bar"><div style="width: <?= min(100, $pctConsumo) ?>%; background: var(--purple);"></div></div>
                            </div>
                        </div>
                        <div class="dre-row sub">
                            <span>• Consumo nas Suítes</span>
                            <span class="fw-semibold">R$ <?= number_format($medias["somaConsumoSuites"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row sub">
                            <span>• Vendas Avulsas</span>
                            <span class="fw-semibold">R$ <?= number_format($medias["somaAvulsas"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row text-danger">
                            <strong>Descontos (-)</strong>
                            <span class="fw-bold">- R$ <?= number_format($valorAcresDesc["descontos"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row text-success">
                            <strong>Acréscimos (+)</strong>
                            <span class="fw-bold">+ R$ <?= number_format($valorAcresDesc["acrescimos"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row highlight">
                            <span>Média Consumo / Hospedagem</span>
                            <span>R$ <?= number_format($medias["mediaValorConsumo"], 2, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Formas de Pagamento -->
            <div class="col-12 col-lg-6">
                <div class="dre-card">
                    <div class="dre-card-header">
                        <span><i class="bi bi-credit-card-2-front-fill text-success me-2"></i>Recebimentos por Forma de Pagamento</span>
                        <span class="badge rounded-pill bg-success-subtle text-success">100%</span>
                    </div>
                    <div>
                        <div class="dre-row">
                            <div class="w-100">
                                <div class="d-flex justify-content-between">
                                    <span><strong>PIX</strong> <small class="text-muted">(<?= number_format($pctPix, 1, ',', '.') ?>%)</small></span>
                                    <span class="fw-bold text-success">R$ <?= number_format($medias["somaPix"], 2, ',', '.') ?></span>
                                </div>
                                <div class="mini-bar"><div style="width: <?= min(100, $pctPix) ?>%; background: #10b981;"></div></div>
                            </div>
                        </div>
                        <div class="dre-row">
                            <div class="w-100">
                                <div class="d-flex justify-content-between">
                                    <span><strong>Cartão (Total)</strong> <small class="text-muted">(<?= number_format($pctCartao, 1, ',', '.') ?>%)</small></span>
                                    <span class="fw-bold text-primary">R$ <?= number_format($medias["somaCartao"], 2, ',', '.') ?></span>
                                </div>
                                <div class="mini-bar"><div style="width: <?= min(100, $pctCartao) ?>%; background: #2563eb;"></div></div>
                            </div>
                        </div>
                        <div class="dre-row sub">
                            <span>• Crédito</span>
                            <span class="fw-semibold">R$ <?= number_format($medias["somaCartaoCredito"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row sub">
                            <span>• Débito</span>
                            <span class="fw-semibold">R$ <?= number_format($medias["somaCartaoDebito"], 2, ',', '.') ?></span>
                        </div>
                        <div class="dre-row">
                            <div class="w-100">
                                <div class="d-flex justify-content-between">
                                    <span><strong>Dinheiro</strong> <small class="text-muted">(<?= number_format($pctDin, 1, ',', '.') ?>%)</small></span>
                                    <span class="fw-bold text-dark">R$ <?= number_format($medias["somaDinheiro"], 2, ',', '.') ?></span>
                                </div>
                                <div class="mini-bar"><div style="width: <?= min(100, $pctDin) ?>%; background: #f59e0b;"></div></div>
                            </div>
                        </div>
                        <div class="dre-row highlight">
                            <span>Total Recebido</span>
                            <span class="text-success">R$ <?= number_format($medias["somaDinheiro"] + $medias["somaPix"] + $medias["somaCartao"], 2, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    const form = document.getElementById('formDre');
    const inpPeriod = document.getElementById('inpPeriod');
    const area = document.getElementById('dre-ajax-area');
    const btn = document.getElementById('btnAplicarDre');

    function carregarDreAjax() {
        area.style.opacity = '0.45';
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Carregando...';

        fetch('Dre.php', { method: 'POST', body: new FormData(form) })
            .then(r => r.text())
            .then(html => {
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const novo = doc.getElementById('dre-ajax-area');
                if (novo) {
                    area.innerHTML = novo.innerHTML;
                    document.getElementById('lblPeriodoTopo').textContent = novo.dataset.periodoFmt || '';
                    if (novo.dataset.iniIso) document.getElementById('data_inicio').value = novo.dataset.iniIso;
                    if (novo.dataset.fimIso) document.getElementById('data_fim').value = novo.dataset.fimIso;
                }
            })
            .catch(() => alert('Erro ao atualizar o DRE.'))
            .finally(() => {
                area.style.opacity = '1';
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-search me-1"></i> Aplicar';
            });
    }

    const selMes = document.getElementById('selMesDre');

    document.querySelectorAll('#dreChips .period-chip').forEach(chip => {
        chip.addEventListener('click', () => {
            document.querySelectorAll('#dreChips .period-chip').forEach(c => c.classList.remove('active'));
            chip.classList.add('active');
            if (selMes) selMes.value = '';
            inpPeriod.value = chip.dataset.period;
            carregarDreAjax();
        });
    });

    if (selMes) {
        selMes.addEventListener('change', () => {
            if (!selMes.value) return;
            document.querySelectorAll('#dreChips .period-chip').forEach(c => c.classList.remove('active'));
            inpPeriod.value = 'month';
            carregarDreAjax();
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        const ini = document.getElementById('data_inicio').value;
        const fim = document.getElementById('data_fim').value;
        if (!ini || !fim) return alert('Selecione as datas de início e fim.');
        if (ini > fim) return alert('A data de início deve ser anterior ou igual à data de fim.');
        document.querySelectorAll('#dreChips .period-chip').forEach(c => c.classList.remove('active'));
        if (selMes) selMes.value = '';
        inpPeriod.value = 'custom';
        carregarDreAjax();
    });
})();
</script>
</body>
</html>
