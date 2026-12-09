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

function resolverPeriodoProdutos($period, $customInicio = '', $customFim = '') {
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

function carregarVendasProdutos($conexao, $inicio, $fim) {
    $vendas = [];
    $categoriasMap = [];

    // 1. Vendas em Suítes
    $sqlSuites = "
        SELECT
            rv.idproduto,
            COALESCE(NULLIF(TRIM(p.descricao), ''), CONCAT('Produto #', rv.idproduto)) AS descricao,
            COALESCE(NULLIF(TRIM(p.categoria), ''), 'Sem categoria') AS categoria,
            COALESCE(p.estoque, 0) AS estoque,
            rv.quantidade,
            rv.valorunidade,
            rv.valortotal,
            COALESCE(rl.horafim, rl.horainicio) AS data_venda,
            rl.numquarto,
            rl.idcaixaatual,
            rl.idlocacao
        FROM registravendido rv
        INNER JOIN registralocado rl ON rv.idlocacao = rl.idlocacao
        LEFT JOIN produtos p ON rv.idproduto = p.idproduto
        WHERE rl.horainicio >= ? AND rl.horainicio <= ?
          AND rl.valorquarto IS NOT NULL
        ORDER BY data_venda DESC
    ";
    $stmt = $conexao->prepare($sqlSuites);
    if ($stmt) {
        $stmt->bind_param("ss", $inicio, $fim);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $qtd = (int)$row['quantidade'];
            $vUnit = (float)$row['valorunidade'];
            $vTot = (float)$row['valortotal'];
            if ($vTot <= 0 && $qtd > 0 && $vUnit > 0) {
                $vTot = $qtd * $vUnit;
            }
            $ts = !empty($row['data_venda']) ? strtotime($row['data_venda']) : 0;
            $cat = $row['categoria'];
            $categoriasMap[$cat] = true;
            $vendas[] = [
                'id' => (int)$row['idproduto'],
                'desc' => $row['descricao'],
                'cat' => $cat,
                'est' => (int)$row['estoque'],
                'qtd' => $qtd,
                'vUnit' => round($vUnit, 2),
                'vTot' => round($vTot, 2),
                'ts' => $ts,
                'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                'orig' => 'suite',
                'origLbl' => 'Suíte ' . (int)$row['numquarto'],
                'cx' => (int)$row['idcaixaatual'],
                'loc' => (int)$row['idlocacao']
            ];
        }
        $stmt->close();
    }

    // 2. Vendas Avulsas (excluindo adiantamentos)
    $sqlAvulsas = "
        SELECT
            va.idproduto,
            COALESCE(NULLIF(TRIM(va.descricao), ''), p.descricao, CONCAT('Produto #', va.idproduto)) AS descricao,
            COALESCE(NULLIF(TRIM(p.categoria), ''), 'Avulsa') AS categoria,
            COALESCE(p.estoque, 0) AS estoque,
            va.quantidade,
            va.valorunidade,
            va.valortotal,
            va.horario,
            va.formapagamento,
            va.idcaixa
        FROM vendas_avulsas va
        LEFT JOIN produtos p ON va.idproduto = p.idproduto
        WHERE va.horario >= ? AND va.horario <= ?
          AND COALESCE(va.tipo, '') != 'adiantamento'
        ORDER BY va.horario DESC
    ";
    $stmtAv = @$conexao->prepare($sqlAvulsas);
    if ($stmtAv) {
        $stmtAv->bind_param("ss", $inicio, $fim);
        if (@$stmtAv->execute()) {
            $resAv = $stmtAv->get_result();
            while ($row = $resAv->fetch_assoc()) {
                $qtd = (int)$row['quantidade'];
                $vUnit = (float)$row['valorunidade'];
                $vTot = (float)$row['valortotal'];
                if ($vTot <= 0 && $qtd > 0 && $vUnit > 0) {
                    $vTot = $qtd * $vUnit;
                }
                $ts = !empty($row['horario']) ? strtotime($row['horario']) : 0;
                $cat = $row['categoria'];
                $categoriasMap[$cat] = true;
                $forma = trim((string)($row['formapagamento'] ?? ''));
                $vendas[] = [
                    'id' => (int)$row['idproduto'],
                    'desc' => $row['descricao'],
                    'cat' => $cat,
                    'est' => (int)$row['estoque'],
                    'qtd' => $qtd,
                    'vUnit' => round($vUnit, 2),
                    'vTot' => round($vTot, 2),
                    'ts' => $ts,
                    'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                    'orig' => 'avulsa',
                    'origLbl' => $forma !== '' ? ("Avulsa ($forma)") : 'Avulsa',
                    'cx' => (int)$row['idcaixa'],
                    'loc' => 0
                ];
            }
        }
        $stmtAv->close();
    }

    $categorias = array_keys($categoriasMap);
    sort($categorias, SORT_NATURAL | SORT_FLAG_CASE);

    return [
        'data_inicio_fmt' => date('d/m/Y', strtotime($inicio)),
        'data_fim_fmt' => date('d/m/Y', strtotime($fim)),
        'data_inicio_iso' => date('Y-m-d', strtotime($inicio)),
        'data_fim_iso' => date('Y-m-d', strtotime($fim)),
        'categorias' => $categorias,
        'vendas' => $vendas
    ];
}

// Endpoint AJAX: histórico completo (última venda geral + últimas 60 ocorrências) de um produto específico
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historico') {
    header('Content-Type: application/json; charset=utf-8');
    $idProd = isset($_GET['idproduto']) ? (int)$_GET['idproduto'] : 0;
    if ($idProd <= 0) {
        echo json_encode(['ok' => false, 'msg' => 'Produto inválido']);
        exit;
    }

    $info = ['id' => $idProd, 'desc' => "Produto #$idProd", 'cat' => 'Sem categoria', 'est' => 0, 'preco' => 0];
    $stmtP = $conexao->prepare("SELECT descricao, categoria, estoque, valorproduto FROM produtos WHERE idproduto = ? LIMIT 1");
    if ($stmtP) {
        $stmtP->bind_param("i", $idProd);
        $stmtP->execute();
        $resP = $stmtP->get_result();
        if ($rowP = $resP->fetch_assoc()) {
            $info['desc'] = $rowP['descricao'] ?: $info['desc'];
            $info['cat'] = trim((string)($rowP['categoria'] ?? '')) ?: 'Sem categoria';
            $info['est'] = (int)$rowP['estoque'];
            $info['preco'] = (float)$rowP['valorproduto'];
        }
        $stmtP->close();
    }

    $historico = [];
    $sqlHS = "
        SELECT COALESCE(rl.horafim, rl.horainicio) AS data_venda,
               rl.numquarto, rl.idcaixaatual, rl.idlocacao,
               rv.quantidade, rv.valorunidade, rv.valortotal
        FROM registravendido rv
        INNER JOIN registralocado rl ON rv.idlocacao = rl.idlocacao
        WHERE rv.idproduto = ?
        ORDER BY data_venda DESC
        LIMIT 60
    ";
    $stmtHS = $conexao->prepare($sqlHS);
    if ($stmtHS) {
        $stmtHS->bind_param("i", $idProd);
        $stmtHS->execute();
        $resHS = $stmtHS->get_result();
        while ($r = $resHS->fetch_assoc()) {
            $ts = !empty($r['data_venda']) ? strtotime($r['data_venda']) : 0;
            $qtd = (int)$r['quantidade'];
            $vu = (float)$r['valorunidade'];
            $vt = (float)$r['valortotal'] > 0 ? (float)$r['valortotal'] : ($qtd * $vu);
            $historico[] = [
                'ts' => $ts,
                'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                'orig' => 'Suíte ' . (int)$r['numquarto'],
                'cx' => (int)$r['idcaixaatual'],
                'loc' => (int)$r['idlocacao'],
                'qtd' => $qtd,
                'vUnit' => round($vu, 2),
                'vTot' => round($vt, 2)
            ];
        }
        $stmtHS->close();
    }

    $sqlHA = "
        SELECT horario, formapagamento, idcaixa, quantidade, valorunidade, valortotal
        FROM vendas_avulsas
        WHERE idproduto = ? AND COALESCE(tipo, '') != 'adiantamento'
        ORDER BY horario DESC
        LIMIT 60
    ";
    $stmtHA = @$conexao->prepare($sqlHA);
    if ($stmtHA) {
        $stmtHA->bind_param("i", $idProd);
        if (@$stmtHA->execute()) {
            $resHA = $stmtHA->get_result();
            while ($r = $resHA->fetch_assoc()) {
                $ts = !empty($r['horario']) ? strtotime($r['horario']) : 0;
                $qtd = (int)$r['quantidade'];
                $vu = (float)$r['valorunidade'];
                $vt = (float)$r['valortotal'] > 0 ? (float)$r['valortotal'] : ($qtd * $vu);
                $fp = trim((string)($r['formapagamento'] ?? ''));
                $historico[] = [
                    'ts' => $ts,
                    'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                    'orig' => $fp !== '' ? "Avulsa ($fp)" : 'Avulsa',
                    'cx' => (int)$r['idcaixa'],
                    'loc' => 0,
                    'qtd' => $qtd,
                    'vUnit' => round($vu, 2),
                    'vTot' => round($vt, 2)
                ];
            }
        }
        $stmtHA->close();
    }

    usort($historico, fn($a, $b) => $b['ts'] <=> $a['ts']);
    $historico = array_slice($historico, 0, 60);

    echo json_encode([
        'ok' => true,
        'produto' => $info,
        'ultima_venda_geral' => !empty($historico) ? $historico[0]['dt'] : 'Nunca vendido',
        'ultima_origem_geral' => !empty($historico) ? $historico[0]['orig'] : '—',
        'historico' => $historico
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Endpoint AJAX: dados do período
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $period = $_GET['period'] ?? 'this_month';
    $cIni = $_GET['data_inicio'] ?? '';
    $cFim = $_GET['data_fim'] ?? '';
    list($ini, $fim) = resolverPeriodoProdutos($period, $cIni, $cFim);
    echo json_encode(carregarVendasProdutos($conexao, $ini, $fim), JSON_UNESCAPED_UNICODE);
    exit;
}

// Carga inicial (Este Mês)
$selectedPeriod = $_GET['period'] ?? 'this_month';
list($dataInicio, $dataFim) = resolverPeriodoProdutos($selectedPeriod);
$initialPayload = carregarVendasProdutos($conexao, $dataInicio, $dataFim);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relatório de Produtos Vendidos - Motel Inteligente</title>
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
            padding: 14px 16px;
            height: 100%;
            box-shadow: 0 6px 16px -10px rgba(15, 23, 42, 0.07);
            border-left-width: 4px;
        }
        .kpi-label {
            font-size: 0.72rem;
            color: var(--text-muted);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }
        .kpi-value {
            font-size: 1.4rem;
            font-weight: 800;
            color: var(--text-main);
            line-height: 1.2;
        }
        @media (min-width: 768px) {
            .kpi-value { font-size: 1.6rem; }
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
        .period-chip:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .period-chip.active {
            background: #0f172a;
            border-color: #0f172a;
            color: #fff;
        }
        .table-card {
            background: #fff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 8px 20px -12px rgba(15, 23, 42, 0.1);
        }
        .report-table {
            margin-bottom: 0;
            font-size: 0.89rem;
        }
        .report-table thead th {
            background: #f8fafc;
            color: #334155;
            font-weight: 700;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 2px solid #e2e8f0;
            padding: 12px 10px;
            white-space: nowrap;
            cursor: pointer;
            user-select: none;
            transition: background 0.12s;
        }
        .report-table thead th:hover {
            background: #eef2ff;
            color: var(--primary);
        }
        .report-table thead th.sorted {
            background: #eff6ff;
            color: var(--primary);
        }
        .sort-icon {
            display: inline-block;
            margin-left: 4px;
            opacity: 0.35;
            font-size: 0.75rem;
        }
        th.sorted .sort-icon {
            opacity: 1;
        }
        .report-table tbody tr {
            cursor: pointer;
            transition: background 0.1s;
        }
        .report-table tbody tr:hover {
            background: #f1f5f9 !important;
        }
        .report-table tbody td {
            padding: 10px;
            vertical-align: middle;
            border-color: #f1f5f9;
        }
        .badge-soft-blue { background: #dbeafe; color: #1d4ed8; font-weight: 700; }
        .badge-soft-purple { background: #ede9fe; color: #6d28d9; font-weight: 600; }
        .badge-soft-slate { background: #f1f5f9; color: #475569; font-weight: 600; }
        .badge-soft-red { background: #fee2e2; color: #b91c1c; font-weight: 700; }
        .badge-soft-amber { background: #fef3c7; color: #b45309; font-weight: 700; }
        .mode-btn.active {
            background: var(--primary) !important;
            color: #fff !important;
            border-color: var(--primary) !important;
        }
        .bottom-navbar .nav-link.ativo {
            background-color: rgba(255, 255, 255, 0.22);
            font-weight: 700;
        }
        .bottom-navbar .nav-link {
            padding: 12px 8px;
            font-size: 0.92rem;
        }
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
                <i class="bi bi-box-seam-fill fs-4 text-info"></i>
                <h4 class="mb-0 fw-bold">Relatório de Produtos Vendidos</h4>
            </div>
            <div class="small text-white-50">
                Período: <strong class="text-white" id="lblPeriodoAtivo"><?= htmlspecialchars($initialPayload['data_inicio_fmt']) ?> a <?= htmlspecialchars($initialPayload['data_fim_fmt']) ?></strong>
                &nbsp;•&nbsp; Clique em qualquer coluna para ordenar ou em um item para ver o histórico completo
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2 no-print">
            <a href="RelatorioLocacoes.php" class="btn btn-outline-light btn-sm fw-semibold">
                <i class="bi bi-door-open me-1"></i> Ir p/ Locações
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
        <!-- Atalhos de período -->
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

        <!-- Filtros instantâneos em memória -->
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-bold text-muted mb-1">Buscar Produto (código ou nome)</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="txtBusca" class="form-control" placeholder="Ex: cigarro, cerveja, água, 15..." autocomplete="off">
                    <button class="btn btn-outline-secondary" type="button" onclick="limparBusca()" title="Limpar busca">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold text-muted mb-1">Categoria</label>
                <select id="selCategoria" class="form-select form-select-sm">
                    <option value="all">Todas</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold text-muted mb-1">Origem</label>
                <select id="selOrigem" class="form-select form-select-sm">
                    <option value="all">Todas (Suítes + Avulsas)</option>
                    <option value="suite">Somente Suítes</option>
                    <option value="avulsa">Somente Avulsas</option>
                </select>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-bold text-muted mb-1">Modo de Visualização</label>
                <div class="btn-group btn-group-sm w-100" role="group">
                    <button type="button" class="btn btn-outline-primary fw-semibold mode-btn active" id="btnModoConsolidado" onclick="setModo('consolidado')">
                        <i class="bi bi-bar-chart-steps me-1"></i> Consolidado
                    </button>
                    <button type="button" class="btn btn-outline-primary fw-semibold mode-btn" id="btnModoDetalhado" onclick="setModo('detalhado')">
                        <i class="bi bi-clock-history me-1"></i> Venda a Venda
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="row g-2 g-md-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="kpi-card" style="border-left-color: var(--emerald);">
                <div class="kpi-label">Faturamento Filtrado</div>
                <div class="kpi-value text-success" id="kpiFaturamento">R$ 0,00</div>
                <div class="small text-muted" id="kpiFatSub">Produtos no filtro atual</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="kpi-card" style="border-left-color: var(--primary);">
                <div class="kpi-label">Unidades Vendidas</div>
                <div class="kpi-value text-primary" id="kpiUnidades">0 un</div>
                <div class="small text-muted" id="kpiUnSub">Soma das quantidades</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="kpi-card" style="border-left-color: var(--purple);">
                <div class="kpi-label">Itens / Registros</div>
                <div class="kpi-value" style="color: var(--purple);" id="kpiItens">0</div>
                <div class="small text-muted" id="kpiItensSub">Produtos distintos</div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="kpi-card" style="border-left-color: var(--amber);">
                <div class="kpi-label">Destaque / Última Venda</div>
                <div class="kpi-value fs-5" id="kpiDestaque">—</div>
                <div class="small text-muted text-truncate" id="kpiDestaqueSub">Sem vendas no filtro</div>
            </div>
        </div>
    </div>

    <!-- Tabela -->
    <div class="table-card">
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom bg-light">
            <span class="small fw-semibold text-muted" id="lblResumoTabela">Carregando...</span>
            <span class="small text-muted d-none d-md-inline">
                <i class="bi bi-arrow-down-up me-1"></i> Clique nos títulos das colunas para ordenar
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover report-table" id="tabelaProdutos">
                <thead id="theadProdutos"></thead>
                <tbody id="tbodyProdutos"></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Histórico do Produto -->
<div class="modal fade" id="modalHistorico" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modTitulo">Histórico do Produto</h5>
                    <small class="text-white-50" id="modSubtitulo">Carregando informações...</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <div class="row g-2 mb-3">
                    <div class="col-4">
                        <div class="kpi-card" style="border-left-color: var(--primary);">
                            <div class="kpi-label">No Período</div>
                            <div class="kpi-value fs-5 text-primary" id="modKpiPeriodo">0 un</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="kpi-card" style="border-left-color: var(--emerald);">
                            <div class="kpi-label">Receita no Período</div>
                            <div class="kpi-value fs-5 text-success" id="modKpiReceita">R$ 0,00</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="kpi-card" style="border-left-color: var(--amber);">
                            <div class="kpi-label">Última Venda Geral</div>
                            <div class="kpi-value fs-6" id="modKpiUltima">—</div>
                            <div class="small text-muted" id="modKpiUltimaOrig"></div>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-3 border overflow-hidden">
                    <div class="px-3 py-2 bg-light border-bottom small fw-bold text-muted">
                        Últimas vendas registradas (histórico geral do produto)
                    </div>
                    <div class="table-responsive" style="max-height: 360px;">
                        <table class="table table-sm table-striped mb-0 small">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Data / Hora</th>
                                    <th>Origem</th>
                                    <th class="text-center">Caixa</th>
                                    <th class="text-center">Qtd</th>
                                    <th class="text-end">Vlr Unit.</th>
                                    <th class="text-end">Total</th>
                                </tr>
                            </thead>
                            <tbody id="modTbody">
                                <tr><td colspan="6" class="text-center py-4 text-muted">Carregando...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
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

let vendasPeriodo = [];
let modoAtual = 'consolidado'; // 'consolidado' | 'detalhado'
let sortState = { col: 'qtd', dir: 'desc' };
let linhasExibidas = [];
let modalHist = null;

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const fmtPct = (v) => (Number(v) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

const COLS_CONSOLIDADO = [
    { key: 'id', label: 'Cód', align: 'center', type: 'num' },
    { key: 'desc', label: 'Produto', align: 'start', type: 'str' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'qtd', label: 'Qtd Vendida', align: 'center', type: 'num' },
    { key: 'vendas', label: 'Vendas', align: 'center', type: 'num' },
    { key: 'vUnit', label: 'Vlr Unit.', align: 'end', type: 'num' },
    { key: 'vTot', label: 'Vlr Total', align: 'end', type: 'num' },
    { key: 'pct', label: '% Fat.', align: 'end', type: 'num' },
    { key: 'ultTs', label: 'Última Venda', align: 'center', type: 'num' },
    { key: 'est', label: 'Estoque', align: 'center', type: 'num' }
];

const COLS_DETALHADO = [
    { key: 'ts', label: 'Data / Hora', align: 'center', type: 'num' },
    { key: 'id', label: 'Cód', align: 'center', type: 'num' },
    { key: 'desc', label: 'Produto', align: 'start', type: 'str' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'origLbl', label: 'Origem', align: 'center', type: 'str' },
    { key: 'cx', label: 'Caixa', align: 'center', type: 'num' },
    { key: 'qtd', label: 'Qtd', align: 'center', type: 'num' },
    { key: 'vUnit', label: 'Vlr Unit.', align: 'end', type: 'num' },
    { key: 'vTot', label: 'Vlr Total', align: 'end', type: 'num' }
];

function aplicarPayload(data) {
    vendasPeriodo = Array.isArray(data.vendas) ? data.vendas : [];
    document.getElementById('lblPeriodoAtivo').textContent = `${data.data_inicio_fmt} a ${data.data_fim_fmt}`;
    document.getElementById('inpDataInicio').value = data.data_inicio_iso;
    document.getElementById('inpDataFim').value = data.data_fim_iso;

    const selCat = document.getElementById('selCategoria');
    const prevCat = selCat.value;
    selCat.innerHTML = '<option value="all">Todas as Categorias</option>';
    (data.categorias || []).forEach(c => {
        const opt = document.createElement('option');
        opt.value = c;
        opt.textContent = c;
        selCat.appendChild(opt);
    });
    if ([...selCat.options].some(o => o.value === prevCat)) {
        selCat.value = prevCat;
    }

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
        const resp = await fetch('RelatorioProdutos.php?' + params.toString());
        const json = await resp.json();
        aplicarPayload(json);
    } catch (e) {
        alert('Erro ao carregar dados do período.');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-search me-1"></i> Consultar';
    }
}

function setModo(modo) {
    modoAtual = modo;
    document.getElementById('btnModoConsolidado').classList.toggle('active', modo === 'consolidado');
    document.getElementById('btnModoDetalhado').classList.toggle('active', modo === 'detalhado');
    sortState = modo === 'consolidado' ? { col: 'qtd', dir: 'desc' } : { col: 'ts', dir: 'desc' };
    renderizar();
}

function ordenarPor(colKey) {
    if (sortState.col === colKey) {
        sortState.dir = sortState.dir === 'asc' ? 'desc' : 'asc';
    } else {
        const cols = modoAtual === 'consolidado' ? COLS_CONSOLIDADO : COLS_DETALHADO;
        const meta = cols.find(c => c.key === colKey);
        sortState = { col: colKey, dir: (meta && meta.type === 'str') ? 'asc' : 'desc' };
    }
    renderizar();
}

function limparBusca() {
    document.getElementById('txtBusca').value = '';
    renderizar();
    document.getElementById('txtBusca').focus();
}

function renderizar() {
    const busca = document.getElementById('txtBusca').value.trim().toLowerCase();
    const cat = document.getElementById('selCategoria').value;
    const orig = document.getElementById('selOrigem').value;

    let filtradas = vendasPeriodo.filter(v => {
        if (orig !== 'all' && v.orig !== orig) return false;
        if (cat !== 'all' && v.cat !== cat) return false;
        if (busca) {
            const ok = v.desc.toLowerCase().includes(busca)
                || String(v.id).includes(busca)
                || v.cat.toLowerCase().includes(busca)
                || v.origLbl.toLowerCase().includes(busca);
            if (!ok) return false;
        }
        return true;
    });

    let totalValor = 0, totalUn = 0, ultTsFiltro = 0, ultDtFiltro = '';
    filtradas.forEach(v => {
        totalValor += v.vTot;
        totalUn += v.qtd;
        if (v.ts > ultTsFiltro) {
            ultTsFiltro = v.ts;
            ultDtFiltro = v.dt;
        }
    });

    const cols = modoAtual === 'consolidado' ? COLS_CONSOLIDADO : COLS_DETALHADO;
    let rows = [];

    if (modoAtual === 'consolidado') {
        const map = new Map();
        filtradas.forEach(v => {
            let item = map.get(v.id);
            if (!item) {
                item = { id: v.id, desc: v.desc, cat: v.cat, qtd: 0, vendas: 0, vTot: 0, ultTs: 0, ultDt: '—', est: v.est };
                map.set(v.id, item);
            }
            item.qtd += v.qtd;
            item.vendas += 1;
            item.vTot += v.vTot;
            if (v.ts > item.ultTs) {
                item.ultTs = v.ts;
                item.ultDt = v.dt;
            }
        });
        rows = Array.from(map.values()).map(it => ({
            ...it,
            vUnit: it.qtd > 0 ? it.vTot / it.qtd : 0,
            pct: totalValor > 0 ? (it.vTot / totalValor) * 100 : 0
        }));

        document.getElementById('kpiItens').textContent = rows.length + (rows.length === 1 ? ' produto' : ' produtos');
        document.getElementById('kpiItensSub').textContent = `${filtradas.length} lançamentos de venda`;

        if (rows.length > 0) {
            const top = [...rows].sort((a, b) => b.qtd - a.qtd)[0];
            if (busca && ultDtFiltro) {
                document.getElementById('kpiDestaque').textContent = ultDtFiltro;
                document.getElementById('kpiDestaqueSub').textContent = `Última venda • Top: ${top.desc}`;
            } else {
                document.getElementById('kpiDestaque').textContent = top.desc;
                document.getElementById('kpiDestaqueSub').textContent = `${top.qtd} un • ${fmtBRL(top.vTot)}`;
            }
        } else {
            document.getElementById('kpiDestaque').textContent = '—';
            document.getElementById('kpiDestaqueSub').textContent = 'Nenhuma venda no filtro';
        }
    } else {
        rows = [...filtradas];
        document.getElementById('kpiItens').textContent = rows.length + (rows.length === 1 ? ' venda' : ' vendas');
        document.getElementById('kpiItensSub').textContent = 'Histórico venda a venda';
        document.getElementById('kpiDestaque').textContent = ultDtFiltro || '—';
        document.getElementById('kpiDestaqueSub').textContent = ultDtFiltro ? 'Última venda no filtro atual' : 'Nenhuma venda no filtro';
    }

    // Ordenação tipada
    const sortColMeta = cols.find(c => c.key === sortState.col) || cols[0];
    const mult = sortState.dir === 'asc' ? 1 : -1;
    rows.sort((a, b) => {
        const va = a[sortColMeta.key];
        const vb = b[sortColMeta.key];
        if (sortColMeta.type === 'str') {
            return String(va ?? '').localeCompare(String(vb ?? ''), 'pt-BR', { sensitivity: 'base' }) * mult;
        }
        return ((Number(va) || 0) - (Number(vb) || 0)) * mult;
    });

    linhasExibidas = rows;

    // KPIs principais
    document.getElementById('kpiFaturamento').textContent = fmtBRL(totalValor);
    document.getElementById('kpiUnidades').textContent = `${totalUn} un`;
    document.getElementById('lblResumoTabela').textContent =
        `Exibindo ${rows.length} ${modoAtual === 'consolidado' ? 'produtos' : 'vendas'} • Total: ${fmtBRL(totalValor)} (${totalUn} un)`;

    // Thead
    document.getElementById('theadProdutos').innerHTML = '<tr>' + cols.map(c => {
        const isSorted = sortState.col === c.key;
        const icon = isSorted ? (sortState.dir === 'asc' ? '▲' : '▼') : '⇅';
        return `<th class="text-${c.align} ${isSorted ? 'sorted' : ''}" onclick="ordenarPor('${c.key}')">${c.label}<span class="sort-icon">${icon}</span></th>`;
    }).join('') + '</tr>';

    // Tbody
    const tbody = document.getElementById('tbodyProdutos');
    if (rows.length === 0) {
        tbody.innerHTML = `<tr><td colspan="${cols.length}" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Nenhum produto vendido encontrado para os filtros aplicados.</td></tr>`;
        return;
    }

    if (modoAtual === 'consolidado') {
        tbody.innerHTML = rows.map(r => {
            const estBadge = r.est <= 0 ? 'badge-soft-red' : (r.est <= 5 ? 'badge-soft-amber' : 'badge-soft-slate');
            return `<tr onclick="abrirHistorico(${r.id})">
                <td class="text-center text-muted fw-semibold">${r.id}</td>
                <td class="fw-bold">${escHtml(r.desc)}</td>
                <td><span class="badge rounded-pill badge-soft-slate">${escHtml(r.cat)}</span></td>
                <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${r.qtd}</span></td>
                <td class="text-center text-muted">${r.vendas}</td>
                <td class="text-end">${fmtBRL(r.vUnit)}</td>
                <td class="text-end fw-bold text-success">${fmtBRL(r.vTot)}</td>
                <td class="text-end text-muted">${fmtPct(r.pct)}</td>
                <td class="text-center text-nowrap">${escHtml(r.ultDt)}</td>
                <td class="text-center"><span class="badge rounded-pill ${estBadge}">${r.est}</span></td>
            </tr>`;
        }).join('');
    } else {
        tbody.innerHTML = rows.map(r => {
            const origBadge = r.orig === 'avulsa' ? 'badge-soft-purple' : 'badge-soft-slate';
            return `<tr onclick="abrirHistorico(${r.id})">
                <td class="text-center text-nowrap">${escHtml(r.dt)}</td>
                <td class="text-center text-muted fw-semibold">${r.id}</td>
                <td class="fw-bold">${escHtml(r.desc)}</td>
                <td class="text-muted">${escHtml(r.cat)}</td>
                <td class="text-center"><span class="badge rounded-pill ${origBadge}">${escHtml(r.origLbl)}</span></td>
                <td class="text-center text-muted">#${r.cx}</td>
                <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${r.qtd}</span></td>
                <td class="text-end">${fmtBRL(r.vUnit)}</td>
                <td class="text-end fw-bold text-success">${fmtBRL(r.vTot)}</td>
            </tr>`;
        }).join('');
    }
}

async function abrirHistorico(idProduto) {
    if (!modalHist) {
        modalHist = new bootstrap.Modal(document.getElementById('modalHistorico'));
    }
    // Totais no período já carregado
    let qtdPer = 0, valPer = 0, nomeFallback = `Produto #${idProduto}`;
    vendasPeriodo.forEach(v => {
        if (v.id === idProduto) {
            qtdPer += v.qtd;
            valPer += v.vTot;
            nomeFallback = v.desc;
        }
    });

    document.getElementById('modTitulo').textContent = `#${idProduto} — ${nomeFallback}`;
    document.getElementById('modSubtitulo').textContent = 'Buscando histórico completo...';
    document.getElementById('modKpiPeriodo').textContent = `${qtdPer} un`;
    document.getElementById('modKpiReceita').textContent = fmtBRL(valPer);
    document.getElementById('modKpiUltima').textContent = '...';
    document.getElementById('modKpiUltimaOrig').textContent = '';
    document.getElementById('modTbody').innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando...</td></tr>';
    modalHist.show();

    try {
        const resp = await fetch(`RelatorioProdutos.php?ajax=historico&idproduto=${encodeURIComponent(idProduto)}`);
        const data = await resp.json();
        if (!data.ok) throw new Error();
        document.getElementById('modTitulo').textContent = `#${data.produto.id} — ${data.produto.desc}`;
        document.getElementById('modSubtitulo').textContent = `Categoria: ${data.produto.cat} • Estoque atual: ${data.produto.est} un • Preço cadastro: ${fmtBRL(data.produto.preco)}`;
        document.getElementById('modKpiUltima').textContent = data.ultima_venda_geral;
        document.getElementById('modKpiUltimaOrig').textContent = data.ultima_origem_geral;

        if (!data.historico.length) {
            document.getElementById('modTbody').innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">Nenhuma venda registrada para este produto.</td></tr>';
        } else {
            document.getElementById('modTbody').innerHTML = data.historico.map(h => `
                <tr>
                    <td class="text-nowrap">${escHtml(h.dt)}</td>
                    <td>${escHtml(h.orig)}</td>
                    <td class="text-center">#${h.cx}</td>
                    <td class="text-center fw-bold">${h.qtd}</td>
                    <td class="text-end">${fmtBRL(h.vUnit)}</td>
                    <td class="text-end fw-bold text-success">${fmtBRL(h.vTot)}</td>
                </tr>
            `).join('');
        }
    } catch (e) {
        document.getElementById('modTbody').innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">Erro ao carregar histórico do produto.</td></tr>';
    }
}

function exportarCSV() {
    if (!linhasExibidas.length) {
        alert('Nenhum dado para exportar.');
        return;
    }
    const cols = modoAtual === 'consolidado' ? COLS_CONSOLIDADO : COLS_DETALHADO;
    const esc = (v) => {
        const s = String(v ?? '');
        return (s.includes(';') || s.includes('"') || s.includes('\n')) ? '"' + s.replace(/"/g, '""') + '"' : s;
    };
    const lines = [cols.map(c => esc(c.label)).join(';')];
    linhasExibidas.forEach(r => {
        const vals = cols.map(c => {
            if (c.key === 'ultTs') return r.ultDt;
            if (c.key === 'ts') return r.dt;
            if (['vUnit', 'vTot', 'pct'].includes(c.key)) return Number(r[c.key] || 0).toFixed(2).replace('.', ',');
            return r[c.key];
        });
        lines.push(vals.map(esc).join(';'));
    });
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `relatorio_produtos_${modoAtual}.csv`;
    a.click();
}

// Listeners
document.querySelectorAll('#periodChips .period-chip').forEach(btn => {
    btn.addEventListener('click', () => carregarPeriodo(btn.dataset.period));
});
document.getElementById('txtBusca').addEventListener('input', renderizar);
document.getElementById('selCategoria').addEventListener('change', renderizar);
document.getElementById('selOrigem').addEventListener('change', renderizar);

// Init
aplicarPayload(initialData);
</script>
</body>
</html>
