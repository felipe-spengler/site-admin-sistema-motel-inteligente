<?php
date_default_timezone_set('America/Sao_Paulo');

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

function resolverPeriodoLocacoes($period, $customInicio = '', $customFim = '') {
    switch ($period) {
        case 'today':
            $ini = date('Y-m-d') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case '7':
            $ini = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case '30':
            $ini = date('Y-m-d', strtotime('-29 days')) . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'last_month':
            $ini = date('Y-m-01', strtotime('-1 month')) . ' 00:00:00';
            $fim = date('Y-m-t', strtotime('-1 month')) . ' 23:59:59';
            break;
        case 'this_year':
            $ini = date('Y-01-01') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'all':
            $ini = '2020-01-01 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'custom':
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $customInicio) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFim)) {
                $ini = $customInicio . ' 00:00:00';
                $fim = $customFim . ' 23:59:59';
            } else {
                $ini = date('Y-m-01') . ' 00:00:00';
                $fim = date('Y-m-d') . ' 23:59:59';
            }
            break;
        case 'this_month':
        default:
            $ini = date('Y-m-01') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
    }
    return [$ini, $fim];
}

function carregarLocacoesRelatorio($conexao, $inicio, $fim) {
    $locacoes = [];
    $suitesMap = [];
    $catsMap = [];
    $caixasMap = [];

    $sql = "
        SELECT
            rl.idlocacao,
            rl.idcaixaatual,
            rl.numquarto,
            COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto,
            rl.horainicio,
            rl.horafim,
            COALESCE(rl.valorquarto, 0) AS valorquarto,
            COALESCE(rl.valorconsumo, 0) AS valorconsumo,
            COALESCE(rl.pagodinheiro, 0) AS pagodinheiro,
            COALESCE(rl.pagopix, 0) AS pagopix,
            COALESCE(rl.pagocartao, 0) AS pagocartao,
            rl.periodo_locado
        FROM registralocado rl
        LEFT JOIN quartos q ON rl.numquarto = q.numeroquarto
        WHERE rl.horainicio >= ? AND rl.horainicio <= ?
          AND rl.valorquarto IS NOT NULL
        ORDER BY rl.horainicio DESC
    ";

    $stmt = $conexao->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("ss", $inicio, $fim);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $iniTs = !empty($r['horainicio']) ? strtotime($r['horainicio']) : 0;
            $fimTs = !empty($r['horafim']) ? strtotime($r['horafim']) : 0;
            $durMin = ($iniTs && $fimTs && $fimTs > $iniTs) ? (int)max(1, round(($fimTs - $iniTs) / 60)) : 0;

            $pStr = strtolower((string)($r['periodo_locado'] ?? ''));
            $isPernoite = (strpos($pStr, 'pernoite') !== false) || ($durMin >= 360);
            $mod = $isPernoite ? 'Pernoite' : 'Período';

            $vq = round((float)$r['valorquarto'], 2);
            $vc = round((float)$r['valorconsumo'], 2);
            $vt = round($vq + $vc, 2);

            $din = round((float)$r['pagodinheiro'], 2);
            $pix = round((float)$r['pagopix'], 2);
            $car = round((float)$r['pagocartao'], 2);

            $formas = [];
            if ($pix > 0.009) $formas[] = 'PIX';
            if ($car > 0.009) $formas[] = 'Cartão';
            if ($din > 0.009) $formas[] = 'Dinheiro';
            $pagLbl = empty($formas) ? '—' : implode(' + ', $formas);

            $numQ = (int)$r['numquarto'];
            $cat = $r['tipoquarto'];
            $cx = (int)$r['idcaixaatual'];

            $suitesMap[$numQ] = true;
            $catsMap[$cat] = true;
            if ($cx > 0) $caixasMap[$cx] = true;

            $locacoes[] = [
                'id' => (int)$r['idlocacao'],
                'cx' => $cx,
                'q' => $numQ,
                'cat' => $cat,
                'iniTs' => $iniTs,
                'ini' => $iniTs ? date('d/m/Y H:i', $iniTs) : '—',
                'fimTs' => $fimTs,
                'fim' => $fimTs ? date('d/m/Y H:i', $fimTs) : '—',
                'dur' => $durMin,
                'mod' => $mod,
                'vq' => $vq,
                'vc' => $vc,
                'vt' => $vt,
                'din' => $din,
                'pix' => $pix,
                'car' => $car,
                'pag' => $pagLbl,
                'misto' => count($formas) > 1 ? 1 : 0
            ];
        }
        $stmt->close();
    }

    $suites = array_keys($suitesMap);
    sort($suites, SORT_NUMERIC);
    $cats = array_keys($catsMap);
    sort($cats, SORT_NATURAL | SORT_FLAG_CASE);
    $caixas = array_keys($caixasMap);
    rsort($caixas, SORT_NUMERIC);

    return [
        'data_inicio_fmt' => date('d/m/Y', strtotime($inicio)),
        'data_fim_fmt' => date('d/m/Y', strtotime($fim)),
        'data_inicio_iso' => date('Y-m-d', strtotime($inicio)),
        'data_fim_iso' => date('Y-m-d', strtotime($fim)),
        'suites' => $suites,
        'categorias' => $cats,
        'caixas' => $caixas,
        'locacoes' => $locacoes
    ];
}

// Endpoint AJAX: detalhes completos de uma locação (itens consumidos + pagamentos + justificativas)
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detalhes') {
    header('Content-Type: application/json; charset=utf-8');
    $idLoc = isset($_GET['idlocacao']) ? (int)$_GET['idlocacao'] : 0;
    if ($idLoc <= 0) {
        echo json_encode(['ok' => false, 'msg' => 'Locação inválida']);
        exit;
    }

    $loc = null;
    $sqlL = "
        SELECT rl.*, COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto
        FROM registralocado rl
        LEFT JOIN quartos q ON rl.numquarto = q.numeroquarto
        WHERE rl.idlocacao = ?
        LIMIT 1
    ";
    $stmtL = $conexao->prepare($sqlL);
    if ($stmtL) {
        $stmtL->bind_param("i", $idLoc);
        $stmtL->execute();
        $resL = $stmtL->get_result();
        if ($r = $resL->fetch_assoc()) {
            $iniTs = !empty($r['horainicio']) ? strtotime($r['horainicio']) : 0;
            $fimTs = !empty($r['horafim']) ? strtotime($r['horafim']) : 0;
            $durMin = ($iniTs && $fimTs && $fimTs > $iniTs) ? (int)max(1, round(($fimTs - $iniTs) / 60)) : 0;
            $loc = [
                'id' => (int)$r['idlocacao'],
                'cx' => (int)$r['idcaixaatual'],
                'q' => (int)$r['numquarto'],
                'cat' => $r['tipoquarto'],
                'ini' => $iniTs ? date('d/m/Y H:i', $iniTs) : '—',
                'fim' => $fimTs ? date('d/m/Y H:i', $fimTs) : '—',
                'dur' => $durMin,
                'pessoas' => (int)($r['numpessoas'] ?? 2),
                'vq' => round((float)$r['valorquarto'], 2),
                'vc' => round((float)$r['valorconsumo'], 2),
                'vt' => round((float)$r['valorquarto'] + (float)$r['valorconsumo'], 2),
                'din' => round((float)$r['pagodinheiro'], 2),
                'pix' => round((float)$r['pagopix'], 2),
                'car' => round((float)$r['pagocartao'], 2)
            ];
        }
        $stmtL->close();
    }

    if (!$loc) {
        echo json_encode(['ok' => false, 'msg' => 'Locação não encontrada']);
        exit;
    }

    $itens = [];
    $sqlI = "
        SELECT rv.idproduto,
               COALESCE(NULLIF(TRIM(p.descricao), ''), CONCAT('Produto #', rv.idproduto)) AS descricao,
               rv.quantidade, rv.valorunidade, rv.valortotal
        FROM registravendido rv
        LEFT JOIN produtos p ON rv.idproduto = p.idproduto
        WHERE rv.idlocacao = ?
        ORDER BY rv.id ASC
    ";
    $stmtI = $conexao->prepare($sqlI);
    if ($stmtI) {
        $stmtI->bind_param("i", $idLoc);
        $stmtI->execute();
        $resI = $stmtI->get_result();
        while ($ri = $resI->fetch_assoc()) {
            $q = (int)$ri['quantidade'];
            $vu = (float)$ri['valorunidade'];
            $vt = (float)$ri['valortotal'] > 0 ? (float)$ri['valortotal'] : ($q * $vu);
            $itens[] = [
                'id' => (int)$ri['idproduto'],
                'desc' => $ri['descricao'],
                'qtd' => $q,
                'vUnit' => round($vu, 2),
                'vTot' => round($vt, 2)
            ];
        }
        $stmtI->close();
    }

    $justificativas = [];
    $stmtJ = @$conexao->prepare("SELECT tipo, valor, motivo FROM justificativa WHERE idlocacao = ?");
    if ($stmtJ) {
        $stmtJ->bind_param("i", $idLoc);
        if (@$stmtJ->execute()) {
            $resJ = $stmtJ->get_result();
            while ($rj = $resJ->fetch_assoc()) {
                $justificativas[] = [
                    'tipo' => $rj['tipo'],
                    'valor' => round((float)$rj['valor'], 2),
                    'motivo' => $rj['motivo']
                ];
            }
        }
        $stmtJ->close();
    }

    echo json_encode([
        'ok' => true,
        'locacao' => $loc,
        'itens' => $itens,
        'justificativas' => $justificativas
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Endpoint AJAX: dados do período
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $period = $_GET['period'] ?? 'this_month';
    $cIni = $_GET['data_inicio'] ?? '';
    $cFim = $_GET['data_fim'] ?? '';
    list($ini, $fim) = resolverPeriodoLocacoes($period, $cIni, $cFim);
    echo json_encode(carregarLocacoesRelatorio($conexao, $ini, $fim), JSON_UNESCAPED_UNICODE);
    exit;
}

$selectedPeriod = $_GET['period'] ?? 'this_month';
list($dataInicio, $dataFim) = resolverPeriodoLocacoes($selectedPeriod);
$initialPayload = carregarLocacoesRelatorio($conexao, $dataInicio, $dataFim);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relatório de Locações - Motel Inteligente</title>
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
            --cyan: #0891b2;
            --amber: #d97706;
            --purple: #7c3aed;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
            padding-bottom: 92px;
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
            padding: 16px 18px;
            box-shadow: 0 6px 18px -10px rgba(15, 23, 42, 0.08);
        }
        .kpi-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 13px 15px;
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
            font-size: 1.32rem;
            font-weight: 800;
            color: var(--text-main);
            line-height: 1.2;
        }
        @media (min-width: 992px) {
            .kpi-value { font-size: 1.48rem; }
        }
        .period-chip {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
            font-weight: 600;
            font-size: 0.82rem;
            border-radius: 999px;
            padding: 6px 14px;
            transition: all 0.15s ease;
        }
        .period-chip:hover { background: #e2e8f0; color: #0f172a; }
        .period-chip.active { background: #0f172a; border-color: #0f172a; color: #fff; }
        .table-card {
            background: #fff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 8px 20px -12px rgba(15, 23, 42, 0.1);
        }
        .report-table { margin-bottom: 0; font-size: 0.86rem; }
        .report-table thead th {
            background: #f8fafc;
            color: #334155;
            font-weight: 700;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 2px solid #e2e8f0;
            padding: 11px 9px;
            white-space: nowrap;
            cursor: pointer;
            user-select: none;
            transition: background 0.12s;
        }
        .report-table thead th:hover { background: #eef2ff; color: var(--primary); }
        .report-table thead th.sorted { background: #eff6ff; color: var(--primary); }
        .sort-icon { display: inline-block; margin-left: 4px; opacity: 0.35; font-size: 0.72rem; }
        th.sorted .sort-icon { opacity: 1; }
        .report-table tbody tr { cursor: pointer; transition: background 0.1s; }
        .report-table tbody tr:hover { background: #f1f5f9 !important; }
        .report-table tbody td { padding: 9px; vertical-align: middle; border-color: #f1f5f9; }
        .badge-soft-blue { background: #dbeafe; color: #1d4ed8; font-weight: 700; }
        .badge-soft-purple { background: #ede9fe; color: #6d28d9; font-weight: 700; }
        .badge-soft-slate { background: #f1f5f9; color: #475569; font-weight: 600; }
        .badge-soft-green { background: #dcfce7; color: #15803d; font-weight: 600; }
        .bottom-navbar .nav-link.ativo { background-color: rgba(255, 255, 255, 0.22); font-weight: 700; }
        .bottom-navbar .nav-link { padding: 12px 8px; font-size: 0.92rem; }
        @media print {
            .no-print, .bottom-navbar { display: none !important; }
            body { padding-bottom: 0; background: #fff; }
        }
    </style>
</head>
<body>

<div class="container-xl py-3">
    <!-- Hero Header -->
    <div class="page-hero mb-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <i class="bi bi-door-open-fill fs-4 text-info"></i>
                <h4 class="mb-0 fw-bold">Relatório de Locações</h4>
            </div>
            <div class="small text-white-50">
                Período: <strong class="text-white" id="lblPeriodoAtivo"><?= htmlspecialchars($initialPayload['data_inicio_fmt']) ?> a <?= htmlspecialchars($initialPayload['data_fim_fmt']) ?></strong>
                &nbsp;•&nbsp; Clique em qualquer coluna para ordenar ou em uma locação para ver itens consumidos e pagamentos
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2 no-print">
            <a href="RelatorioProdutos.php" class="btn btn-outline-light btn-sm fw-semibold">
                <i class="bi bi-box-seam me-1"></i> Ir p/ Produtos
            </a>
            <button type="button" class="btn btn-success btn-sm fw-semibold" onclick="exportarCSV()">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i> Excel (CSV)
            </button>
            <button type="button" class="btn btn-light btn-sm fw-semibold" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> Imprimir
            </button>
        </div>
    </div>

    <!-- Filtros -->
    <div class="glass-panel mb-3 no-print">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
            <div class="d-flex flex-wrap gap-2" id="periodChips">
                <button type="button" class="period-chip" data-period="today">Hoje</button>
                <button type="button" class="period-chip" data-period="7">7 dias</button>
                <button type="button" class="period-chip active" data-period="this_month">Este Mês</button>
                <button type="button" class="period-chip" data-period="last_month">Mês Passado</button>
                <button type="button" class="period-chip" data-period="this_year">Este Ano</button>
                <button type="button" class="period-chip" data-period="all">Todo Período</button>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <input type="date" id="inpDataInicio" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($initialPayload['data_inicio_iso']) ?>">
                <span class="small text-muted fw-semibold">até</span>
                <input type="date" id="inpDataFim" class="form-control form-control-sm" style="width: 145px;" value="<?= htmlspecialchars($initialPayload['data_fim_iso']) ?>">
                <button type="button" class="btn btn-primary btn-sm fw-semibold px-3" id="btnConsultar" onclick="carregarPeriodo('custom')">
                    <i class="bi bi-search me-1"></i> Consultar
                </button>
            </div>
        </div>

        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
                <label class="form-label small fw-bold text-muted mb-1">Busca Rápida</label>
                <input type="text" id="txtBusca" class="form-control form-control-sm" placeholder="ID, suíte, caixa, categoria..." autocomplete="off">
            </div>
            <div class="col-4 col-md-1">
                <label class="form-label small fw-bold text-muted mb-1">Suíte</label>
                <select id="selSuite" class="form-select form-select-sm"><option value="all">Todas</option></select>
            </div>
            <div class="col-8 col-md-2">
                <label class="form-label small fw-bold text-muted mb-1">Categoria</label>
                <select id="selCategoria" class="form-select form-select-sm"><option value="all">Todas</option></select>
            </div>
            <div class="col-4 col-md-1">
                <label class="form-label small fw-bold text-muted mb-1">Caixa</label>
                <select id="selCaixa" class="form-select form-select-sm"><option value="all">Todos</option></select>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-bold text-muted mb-1">Pagamento</label>
                <select id="selPagamento" class="form-select form-select-sm">
                    <option value="all">Todos</option>
                    <option value="pix">PIX</option>
                    <option value="cartao">Cartão</option>
                    <option value="dinheiro">Dinheiro</option>
                    <option value="misto">Misto</option>
                </select>
            </div>
            <div class="col-4 col-md-1">
                <label class="form-label small fw-bold text-muted mb-1">Consumo</label>
                <select id="selConsumo" class="form-select form-select-sm">
                    <option value="all">Todos</option>
                    <option value="com">Com</option>
                    <option value="sem">Sem</option>
                </select>
            </div>
            <div class="col-8 col-md-1">
                <label class="form-label small fw-bold text-muted mb-1">Tipo</label>
                <select id="selModalidade" class="form-select form-select-sm">
                    <option value="all">Todos</option>
                    <option value="Período">Período</option>
                    <option value="Pernoite">Pernoite</option>
                </select>
            </div>
            <div class="col-4 col-md-1 d-grid">
                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="limparFiltros()" title="Limpar filtros">Limpar</button>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="row row-cols-2 row-cols-lg-5 g-2 g-md-3 mb-3">
        <div class="col">
            <div class="kpi-card" style="border-left-color: var(--primary);">
                <div class="kpi-label">Total Locações</div>
                <div class="kpi-value text-primary" id="kpiQtd">0</div>
                <div class="small text-muted" id="kpiQtdSub">0 pernoites</div>
            </div>
        </div>
        <div class="col">
            <div class="kpi-card" style="border-left-color: var(--emerald);">
                <div class="kpi-label">Faturamento Total</div>
                <div class="kpi-value text-success" id="kpiTotal">R$ 0,00</div>
                <div class="small text-muted text-truncate" id="kpiTotalSub">PIX / Cart / Din</div>
            </div>
        </div>
        <div class="col">
            <div class="kpi-card" style="border-left-color: var(--cyan);">
                <div class="kpi-label">Receita Quartos</div>
                <div class="kpi-value" style="color: var(--cyan);" id="kpiQuartos">R$ 0,00</div>
                <div class="small text-muted" id="kpiQuartosSub">0,0% do total</div>
            </div>
        </div>
        <div class="col">
            <div class="kpi-card" style="border-left-color: var(--purple);">
                <div class="kpi-label">Receita Consumo</div>
                <div class="kpi-value" style="color: var(--purple);" id="kpiConsumo">R$ 0,00</div>
                <div class="small text-muted" id="kpiConsumoSub">0% consumiram</div>
            </div>
        </div>
        <div class="col col-12">
            <div class="kpi-card" style="border-left-color: var(--amber);">
                <div class="kpi-label">Ticket Médio</div>
                <div class="kpi-value" style="color: var(--amber);" id="kpiTicket">R$ 0,00</div>
                <div class="small text-muted" id="kpiTicketSub">Permanência: —</div>
            </div>
        </div>
    </div>

    <!-- Tabela -->
    <div class="table-card">
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom bg-light">
            <span class="small fw-semibold text-muted" id="lblResumoTabela">Carregando...</span>
            <span class="small text-muted d-none d-md-inline">
                <i class="bi bi-arrow-down-up me-1"></i> Clique nos títulos para ordenar • Clique na linha para ver consumo
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover report-table">
                <thead id="theadLocacoes"></thead>
                <tbody id="tbodyLocacoes"></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Detalhes da Locação -->
<div class="modal fade" id="modalLocacao" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modLocTitulo">Detalhes da Locação</h5>
                    <small class="text-white-50" id="modLocSub">Carregando...</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light" id="modLocBody">
                <div class="text-center py-5 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando detalhes...</div>
            </div>
            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<?php include 'menu.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const initialData = <?= json_encode($initialPayload, JSON_UNESCAPED_UNICODE) ?>;

let locacoesPeriodo = [];
let sortState = { col: 'iniTs', dir: 'desc' };
let linhasExibidas = [];
let modalLoc = null;

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const fmtDur = (min) => {
    const m = Number(min) || 0;
    if (m <= 0) return '—';
    const h = Math.floor(m / 60);
    const r = m % 60;
    return h === 0 ? `${r}m` : `${h}h ${String(r).padStart(2, '0')}m`;
};
const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

const COLS = [
    { key: 'id', label: 'ID', align: 'center', type: 'num' },
    { key: 'cx', label: 'Caixa', align: 'center', type: 'num' },
    { key: 'iniTs', label: 'Início', align: 'center', type: 'num' },
    { key: 'fimTs', label: 'Término', align: 'center', type: 'num' },
    { key: 'dur', label: 'Duração', align: 'center', type: 'num' },
    { key: 'q', label: 'Suíte', align: 'center', type: 'num' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'mod', label: 'Tipo', align: 'center', type: 'str' },
    { key: 'vq', label: 'Vlr Quarto', align: 'end', type: 'num' },
    { key: 'vc', label: 'Consumo', align: 'end', type: 'num' },
    { key: 'vt', label: 'Total', align: 'end', type: 'num' },
    { key: 'pag', label: 'Pagamento', align: 'center', type: 'str' }
];

function popularSelect(id, items, defaultLabel, prefix = '') {
    const sel = document.getElementById(id);
    const prev = sel.value;
    sel.innerHTML = `<option value="all">${defaultLabel}</option>`;
    (items || []).forEach(it => {
        const opt = document.createElement('option');
        opt.value = String(it);
        opt.textContent = prefix + it;
        sel.appendChild(opt);
    });
    if ([...sel.options].some(o => o.value === prev)) sel.value = prev;
}

function aplicarPayload(data) {
    locacoesPeriodo = Array.isArray(data.locacoes) ? data.locacoes : [];
    document.getElementById('lblPeriodoAtivo').textContent = `${data.data_inicio_fmt} a ${data.data_fim_fmt}`;
    document.getElementById('inpDataInicio').value = data.data_inicio_iso;
    document.getElementById('inpDataFim').value = data.data_fim_iso;

    popularSelect('selSuite', data.suites, 'Todas', 'Suíte ');
    popularSelect('selCategoria', data.categorias, 'Todas');
    popularSelect('selCaixa', data.caixas, 'Todos', '#');

    renderizar();
}

async function carregarPeriodo(period) {
    document.querySelectorAll('#periodChips .period-chip').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.period === period);
    });
    const btn = document.getElementById('btnConsultar');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Buscando...';

    const params = new URLSearchParams({ ajax: '1', period });
    if (period === 'custom') {
        params.set('data_inicio', document.getElementById('inpDataInicio').value);
        params.set('data_fim', document.getElementById('inpDataFim').value);
    }

    try {
        const resp = await fetch('RelatorioLocacoes.php?' + params.toString());
        const json = await resp.json();
        aplicarPayload(json);
    } catch (e) {
        alert('Erro ao carregar locações do período.');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-search me-1"></i> Consultar';
    }
}

function ordenarPor(colKey) {
    if (sortState.col === colKey) {
        sortState.dir = sortState.dir === 'asc' ? 'desc' : 'asc';
    } else {
        const meta = COLS.find(c => c.key === colKey);
        sortState = { col: colKey, dir: (meta && meta.type === 'str') ? 'asc' : 'desc' };
    }
    renderizar();
}

function limparFiltros() {
    document.getElementById('txtBusca').value = '';
    ['selSuite', 'selCategoria', 'selCaixa', 'selPagamento', 'selConsumo', 'selModalidade'].forEach(id => {
        document.getElementById(id).value = 'all';
    });
    renderizar();
}

function renderizar() {
    const busca = document.getElementById('txtBusca').value.trim().toLowerCase();
    const suite = document.getElementById('selSuite').value;
    const cat = document.getElementById('selCategoria').value;
    const cx = document.getElementById('selCaixa').value;
    const pag = document.getElementById('selPagamento').value;
    const cons = document.getElementById('selConsumo').value;
    const mod = document.getElementById('selModalidade').value;

    let rows = locacoesPeriodo.filter(l => {
        if (suite !== 'all' && String(l.q) !== suite) return false;
        if (cat !== 'all' && l.cat !== cat) return false;
        if (cx !== 'all' && String(l.cx) !== cx) return false;
        if (pag === 'pix' && l.pix <= 0.009) return false;
        if (pag === 'cartao' && l.car <= 0.009) return false;
        if (pag === 'dinheiro' && l.din <= 0.009) return false;
        if (pag === 'misto' && !l.misto) return false;
        if (cons === 'com' && l.vc <= 0.009) return false;
        if (cons === 'sem' && l.vc > 0.009) return false;
        if (mod !== 'all' && l.mod !== mod) return false;
        if (busca) {
            const ok = String(l.id).includes(busca)
                || String(l.q).includes(busca)
                || String(l.cx).includes(busca)
                || l.cat.toLowerCase().includes(busca)
                || l.pag.toLowerCase().includes(busca)
                || l.mod.toLowerCase().includes(busca);
            if (!ok) return false;
        }
        return true;
    });

    const sortMeta = COLS.find(c => c.key === sortState.col) || COLS[2];
    const mult = sortState.dir === 'asc' ? 1 : -1;
    rows.sort((a, b) => {
        const va = a[sortMeta.key];
        const vb = b[sortMeta.key];
        if (sortMeta.type === 'str') {
            return String(va ?? '').localeCompare(String(vb ?? ''), 'pt-BR', { sensitivity: 'base' }) * mult;
        }
        return ((Number(va) || 0) - (Number(vb) || 0)) * mult;
    });

    linhasExibidas = rows;

    // KPIs
    let somaQ = 0, somaC = 0, somaPix = 0, somaCar = 0, somaDin = 0, pernoites = 0, comCons = 0, somaDur = 0;
    rows.forEach(l => {
        somaQ += l.vq;
        somaC += l.vc;
        somaPix += l.pix;
        somaCar += l.car;
        somaDin += l.din;
        if (l.mod === 'Pernoite') pernoites++;
        if (l.vc > 0.009) comCons++;
        somaDur += l.dur;
    });
    const somaTot = somaQ + somaC;
    const qtd = rows.length;
    const pctQ = somaTot > 0 ? (somaQ / somaTot * 100) : 0;
    const pctC = somaTot > 0 ? (somaC / somaTot * 100) : 0;
    const pctComCons = qtd > 0 ? (comCons / qtd * 100) : 0;
    const ticket = qtd > 0 ? (somaTot / qtd) : 0;
    const durMed = qtd > 0 ? Math.round(somaDur / qtd) : 0;

    document.getElementById('kpiQtd').textContent = qtd;
    document.getElementById('kpiQtdSub').textContent = `${pernoites} pernoites • ${qtd - pernoites} períodos`;
    document.getElementById('kpiTotal').textContent = fmtBRL(somaTot);
    document.getElementById('kpiTotalSub').textContent = `PIX ${Math.round(somaPix)} • Cart ${Math.round(somaCar)} • Din ${Math.round(somaDin)}`;
    document.getElementById('kpiQuartos').textContent = fmtBRL(somaQ);
    document.getElementById('kpiQuartosSub').textContent = `${pctQ.toFixed(1).replace('.', ',')}% do faturamento`;
    document.getElementById('kpiConsumo').textContent = fmtBRL(somaC);
    document.getElementById('kpiConsumoSub').textContent = `${pctC.toFixed(1).replace('.', ',')}% • ${Math.round(pctComCons)}% consumiram`;
    document.getElementById('kpiTicket').textContent = fmtBRL(ticket);
    document.getElementById('kpiTicketSub').textContent = `Permanência média: ${fmtDur(durMed)}`;
    document.getElementById('lblResumoTabela').textContent = `Exibindo ${qtd} locações • Total: ${fmtBRL(somaTot)}`;

    // Thead
    document.getElementById('theadLocacoes').innerHTML = '<tr>' + COLS.map(c => {
        const isSorted = sortState.col === c.key;
        const icon = isSorted ? (sortState.dir === 'asc' ? '▲' : '▼') : '⇅';
        return `<th class="text-${c.align} ${isSorted ? 'sorted' : ''}" onclick="ordenarPor('${c.key}')">${c.label}<span class="sort-icon">${icon}</span></th>`;
    }).join('') + '</tr>';

    // Tbody
    const tbody = document.getElementById('tbodyLocacoes');
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="${COLS.length}" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Nenhuma locação encontrada para os filtros aplicados.</td></tr>`;
        return;
    }

    tbody.innerHTML = rows.map(l => {
        const modBadge = l.mod === 'Pernoite' ? 'badge-soft-purple' : 'badge-soft-slate';
        const consClass = l.vc > 0.009 ? 'fw-semibold text-dark' : 'text-muted opacity-50';
        return `<tr onclick="abrirDetalhes(${l.id})">
            <td class="text-center text-muted fw-semibold">${l.id}</td>
            <td class="text-center text-muted">#${l.cx}</td>
            <td class="text-center text-nowrap">${escHtml(l.ini)}</td>
            <td class="text-center text-nowrap">${escHtml(l.fim)}</td>
            <td class="text-center text-muted text-nowrap">${fmtDur(l.dur)}</td>
            <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${l.q}</span></td>
            <td>${escHtml(l.cat)}</td>
            <td class="text-center"><span class="badge rounded-pill ${modBadge}">${escHtml(l.mod)}</span></td>
            <td class="text-end">${fmtBRL(l.vq)}</td>
            <td class="text-end ${consClass}">${fmtBRL(l.vc)}</td>
            <td class="text-end fw-bold text-success">${fmtBRL(l.vt)}</td>
            <td class="text-center small text-nowrap"><span class="badge rounded-pill badge-soft-green">${escHtml(l.pag)}</span></td>
        </tr>`;
    }).join('');
}

async function abrirDetalhes(idLocacao) {
    if (!modalLoc) modalLoc = new bootstrap.Modal(document.getElementById('modalLocacao'));
    document.getElementById('modLocTitulo').textContent = `Locação #${idLocacao}`;
    document.getElementById('modLocSub').textContent = 'Carregando informações...';
    document.getElementById('modLocBody').innerHTML = '<div class="text-center py-5 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando...</div>';
    modalLoc.show();

    try {
        const resp = await fetch(`RelatorioLocacoes.php?ajax=detalhes&idlocacao=${encodeURIComponent(idLocacao)}`);
        const data = await resp.json();
        if (!data.ok) throw new Error();
        const l = data.locacao;
        document.getElementById('modLocTitulo').textContent = `Locação #${l.id} — Suíte ${l.q} (${l.cat})`;
        document.getElementById('modLocSub').textContent = `Caixa #${l.cx} • ${l.ini} até ${l.fim} • Permanência: ${fmtDur(l.dur)} • ${l.pessoas} pessoa(s)`;

        let html = `
            <div class="row g-2 mb-3">
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--cyan);"><div class="kpi-label">Quarto</div><div class="kpi-value fs-5">${fmtBRL(l.vq)}</div></div></div>
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--purple);"><div class="kpi-label">Consumo</div><div class="kpi-value fs-5">${fmtBRL(l.vc)}</div></div></div>
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--emerald);"><div class="kpi-label">Total</div><div class="kpi-value fs-5 text-success">${fmtBRL(l.vt)}</div></div></div>
            </div>
            <div class="bg-white rounded-3 border p-3 mb-3 small">
                <div class="fw-bold text-muted text-uppercase mb-2" style="font-size:0.72rem;">Formas de Pagamento</div>
                <div class="d-flex flex-wrap gap-3">
                    <span><strong>PIX:</strong> ${fmtBRL(l.pix)}</span>
                    <span><strong>Cartão:</strong> ${fmtBRL(l.car)}</span>
                    <span><strong>Dinheiro:</strong> ${fmtBRL(l.din)}</span>
                </div>
            </div>
        `;

        if (data.justificativas && data.justificativas.length) {
            html += `<div class="alert alert-warning py-2 px-3 small mb-3"><strong>Descontos / Acréscimos:</strong><ul class="mb-0 mt-1">` +
                data.justificativas.map(j => `<li><strong>${escHtml(j.tipo)}</strong> (${fmtBRL(j.valor)}): ${escHtml(j.motivo)}</li>`).join('') +
                `</ul></div>`;
        }

        html += `<div class="bg-white rounded-3 border overflow-hidden">
            <div class="px-3 py-2 bg-light border-bottom small fw-bold text-muted">Produtos Consumidos na Suíte (${data.itens.length})</div>`;
        if (!data.itens.length) {
            html += `<div class="text-center py-4 text-muted small">Nenhum produto consumido nesta locação.</div>`;
        } else {
            html += `<div class="table-responsive"><table class="table table-sm table-striped mb-0 small">
                <thead class="table-light"><tr><th class="text-center">Cód</th><th>Produto</th><th class="text-center">Qtd</th><th class="text-end">Unit.</th><th class="text-end">Total</th></tr></thead>
                <tbody>` +
                data.itens.map(it => `<tr>
                    <td class="text-center text-muted">${it.id}</td>
                    <td class="fw-semibold">${escHtml(it.desc)}</td>
                    <td class="text-center fw-bold">${it.qtd}</td>
                    <td class="text-end">${fmtBRL(it.vUnit)}</td>
                    <td class="text-end fw-bold text-success">${fmtBRL(it.vTot)}</td>
                </tr>`).join('') +
                `</tbody></table></div>`;
        }
        html += `</div>`;
        document.getElementById('modLocBody').innerHTML = html;
    } catch (e) {
        document.getElementById('modLocBody').innerHTML = '<div class="text-center py-4 text-danger">Erro ao carregar detalhes da locação.</div>';
    }
}

function exportarCSV() {
    if (!linhasExibidas.length) { alert('Nenhum dado para exportar.'); return; }
    const esc = (v) => {
        const s = String(v ?? '');
        return (s.includes(';') || s.includes('"') || s.includes('\n')) ? '"' + s.replace(/"/g, '""') + '"' : s;
    };
    const lines = [COLS.map(c => esc(c.label)).join(';')];
    linhasExibidas.forEach(l => {
        const vals = COLS.map(c => {
            if (c.key === 'iniTs') return l.ini;
            if (c.key === 'fimTs') return l.fim;
            if (c.key === 'dur') return fmtDur(l.dur);
            if (['vq', 'vc', 'vt'].includes(c.key)) return Number(l[c.key] || 0).toFixed(2).replace('.', ',');
            return l[c.key];
        });
        lines.push(vals.map(esc).join(';'));
    });
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'relatorio_locacoes.csv';
    a.click();
}

document.querySelectorAll('#periodChips .period-chip').forEach(btn => {
    btn.addEventListener('click', () => carregarPeriodo(btn.dataset.period));
});
['txtBusca'].forEach(id => document.getElementById(id).addEventListener('input', renderizar));
['selSuite', 'selCategoria', 'selCaixa', 'selPagamento', 'selConsumo', 'selModalidade'].forEach(id => {
    document.getElementById(id).addEventListener('change', renderizar);
});

aplicarPayload(initialData);
</script>
</body>
</html>
