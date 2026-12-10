<?php
date_default_timezone_set('America/Sao_Paulo');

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

if (!isset($_COOKIE['usuario_cargo'])) {
    header('Location: index.php');
    exit;
}
if ($_COOKIE['usuario_cargo'] !== "admin") {
    header('Location: faltaPermissao.php');
    exit;
}

$conexao = conectarAoBanco();
include 'verificar_acesso.php';

$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conexao, $paginaAtual);
verificarCargoUsuario(['admin', 'gerente']);

if ($conexao === null) {
    die("Erro na conexão com o banco de dados.");
}

function obterAnosDistintos($conexao) {
    $anos = [];
    $res = $conexao->query("SELECT DISTINCT YEAR(horaabre) AS ano FROM caixa WHERE horaabre IS NOT NULL ORDER BY ano DESC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $a = (int)$row['ano'];
            if ($a > 2000) $anos[] = $a;
        }
    }
    $anoAtual = (int)date('Y');
    if (!in_array($anoAtual, $anos, true)) {
        array_unshift($anos, $anoAtual);
    }
    rsort($anos, SORT_NUMERIC);
    return $anos;
}

function montarDadosAnuais($conexao, $ano) {
    $ano = (int)$ano;
    $nomesMeses = [
        1 => "Janeiro", 2 => "Fevereiro", 3 => "Março", 4 => "Abril",
        5 => "Maio", 6 => "Junho", 7 => "Julho", 8 => "Agosto",
        9 => "Setembro", 10 => "Outubro", 11 => "Novembro", 12 => "Dezembro"
    ];
    $curtoMeses = [
        1 => "Jan", 2 => "Fev", 3 => "Mar", 4 => "Abr",
        5 => "Mai", 6 => "Jun", 7 => "Jul", 8 => "Ago",
        9 => "Set", 10 => "Out", 11 => "Nov", 12 => "Dez"
    ];

    $faturamento = array_fill(1, 12, 0.0);
    $locacoes = array_fill(1, 12, 0);

    // Faturamento mensal (hospedagens + consumos + vendas avulsas)
    $sqlFat = "
        SELECT MONTH(c.horaabre) AS mes,
               SUM(
                   COALESCE((SELECT SUM(rl.pagodinheiro + rl.pagopix + rl.pagocartao) FROM registralocado rl WHERE rl.idcaixaatual = c.id), 0) +
                   COALESCE((SELECT SUM(va.valortotal) FROM vendas_avulsas va WHERE va.idcaixa = c.id AND va.tipo != 'adiantamento'), 0)
               ) AS total_faturamento,
               SUM(
                   COALESCE((SELECT COUNT(*) FROM registralocado rl2 WHERE rl2.idcaixaatual = c.id), 0)
               ) AS total_locacoes
        FROM caixa c
        WHERE YEAR(c.horaabre) = ?
        GROUP BY MONTH(c.horaabre)
    ";
    $stmt = $conexao->prepare($sqlFat);
    if ($stmt) {
        $stmt->bind_param("i", $ano);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $m = (int)$row['mes'];
            if ($m >= 1 && $m <= 12) {
                $faturamento[$m] = round((float)($row['total_faturamento'] ?? 0), 2);
                $locacoes[$m] = (int)($row['total_locacoes'] ?? 0);
            }
        }
        $stmt->close();
    }

    $melhorMes = null; $melhorFat = 0.0; $melhorLoc = 0;
    $piorMes = null; $piorFat = null; $piorLoc = 0;
    $totalFat = 0.0; $totalLoc = 0; $mesesAtivos = 0;

    $mesesLista = [];
    $fatAnterior = null;

    for ($m = 1; $m <= 12; $m++) {
        $fat = $faturamento[$m];
        $loc = $locacoes[$m];
        $totalFat += $fat;
        $totalLoc += $loc;

        if ($fat > 0 || $loc > 0) {
            $mesesAtivos++;
            if ($fat > $melhorFat) {
                $melhorFat = $fat;
                $melhorLoc = $loc;
                $melhorMes = $nomesMeses[$m];
            }
            if ($fat > 0 && ($piorFat === null || $fat < $piorFat)) {
                $piorFat = $fat;
                $piorLoc = $loc;
                $piorMes = $nomesMeses[$m];
            }
            $variacao = ($fatAnterior !== null && $fatAnterior > 0)
                ? round((($fat - $fatAnterior) / $fatAnterior) * 100, 1)
                : null;
            $fatAnterior = $fat;

            $mesesLista[] = [
                'mes' => $m,
                'nome' => $nomesMeses[$m],
                'curto' => $curtoMeses[$m],
                'fat' => $fat,
                'loc' => $loc,
                'ticket' => $loc > 0 ? round($fat / $loc, 2) : 0.0,
                'var' => $variacao
            ];
        }
    }

    return [
        'ano' => $ano,
        'total_fat' => round($totalFat, 2),
        'total_loc' => $totalLoc,
        'media_mensal_fat' => $mesesAtivos > 0 ? round($totalFat / $mesesAtivos, 2) : 0.0,
        'media_mensal_loc' => $mesesAtivos > 0 ? round($totalLoc / $mesesAtivos, 1) : 0.0,
        'ticket_medio' => $totalLoc > 0 ? round($totalFat / $totalLoc, 2) : 0.0,
        'meses_ativos' => $mesesAtivos,
        'melhor_mes' => $melhorMes ?? '—',
        'melhor_fat' => round($melhorFat, 2),
        'melhor_loc' => $melhorLoc,
        'pior_mes' => $piorMes ?? '—',
        'pior_fat' => round((float)($piorFat ?? 0), 2),
        'pior_loc' => $piorLoc,
        'labels' => array_values($curtoMeses),
        'serie_fat' => array_values($faturamento),
        'serie_loc' => array_values($locacoes),
        'meses' => $mesesLista
    ];
}

// Endpoint AJAX JSON
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $anoReq = isset($_GET['ano']) ? (int)$_GET['ano'] : (int)date('Y');
    echo json_encode(montarDadosAnuais($conexao, $anoReq), JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

$anosSelect = obterAnosDistintos($conexao);
$anoAtual = (int)date('Y');
$ano = isset($_POST['ano']) ? (int)$_POST['ano'] : (isset($_GET['ano']) ? (int)$_GET['ano'] : $anoAtual);
$initialData = montarDadosAnuais($conexao, $ano);
$conexao->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Evolução Anual de Vendas - Motel Inteligente</title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <style>
        :root {
            --bg-page: #f4f7fb;
            --card-bg: #ffffff;
            --card-border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --primary: #2563eb;
            --emerald: #059669;
            --red: #dc2626;
            --amber: #d97706;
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
        .year-chip {
            border: 1px solid rgba(255, 255, 255, 0.25);
            background: rgba(255, 255, 255, 0.08);
            color: #e2e8f0;
            font-weight: 700;
            font-size: 0.85rem;
            border-radius: 999px;
            padding: 6px 16px;
            transition: all 0.15s ease;
        }
        .year-chip:hover { background: rgba(255, 255, 255, 0.18); color: #fff; }
        .year-chip.active { background: #3b82f6; border-color: #3b82f6; color: #fff; box-shadow: 0 4px 12px rgba(59, 130, 246, 0.4); }
        .kpi-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 15px 16px;
            height: 100%;
            box-shadow: 0 6px 16px -10px rgba(15, 23, 42, 0.08);
            border-left-width: 4px;
        }
        .kpi-label {
            font-size: 0.7rem;
            color: var(--text-muted);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }
        .kpi-value {
            font-size: 1.42rem;
            font-weight: 800;
            line-height: 1.2;
        }
        .panel-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 20px -12px rgba(15, 23, 42, 0.1);
        }
        .panel-header {
            padding: 14px 18px;
            background: #f8fafc;
            border-bottom: 1px solid var(--card-border);
            font-weight: 700;
            font-size: 0.92rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .chart-box {
            position: relative;
            height: 300px;
            padding: 14px 16px;
        }
        .month-table th {
            background: #f8fafc;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #475569;
            padding: 11px 14px;
            border-bottom: 2px solid #e2e8f0;
        }
        .month-table td {
            padding: 12px 14px;
            vertical-align: middle;
            border-color: #f1f5f9;
            font-size: 0.9rem;
        }
        .progress-slim {
            height: 7px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
            min-width: 80px;
        }
        .progress-slim > div {
            height: 100%;
            border-radius: 999px;
            background: linear-gradient(90deg, #2563eb, #0ea5e9);
        }
        .var-up { background: #dcfce7; color: #15803d; font-weight: 700; }
        .var-down { background: #fee2e2; color: #b91c1c; font-weight: 700; }
        .var-flat { background: #f1f5f9; color: #64748b; font-weight: 600; }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
        }
    </style>
</head>
<body>

<div class="container-xl py-3" style="max-width: 1140px;">
    <!-- Hero + Seletor de Ano -->
    <div class="page-hero mb-3">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-graph-up-arrow fs-4 text-info"></i>
                    <h4 class="mb-0 fw-bold">Evolução Anual de Vendas</h4>
                </div>
                <div class="small text-white-50">
                    Unidade <strong class="text-white"><?= htmlspecialchars(ucfirst($filial)) ?></strong>
                    &nbsp;•&nbsp; Comparativo mensal de faturamento, locações e ticket médio (<strong class="text-white" id="lblAnoHero"><?= $ano ?></strong>)
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 no-print">
                <div class="d-flex flex-wrap gap-2" id="yearChips">
                    <?php foreach ($anosSelect as $aOpt): ?>
                        <button type="button" class="year-chip <?= ($aOpt === $ano ? 'active' : '') ?>" data-ano="<?= $aOpt ?>"><?= $aOpt ?></button>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-light btn-sm fw-semibold ms-md-2" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Imprimir
                </button>
            </div>
        </div>
    </div>

    <div id="evolucao-container" style="transition: opacity 0.2s ease;">
        <!-- 4 KPIs -->
        <div class="row g-2 g-md-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--primary);">
                    <div class="kpi-label">Total Anual</div>
                    <div class="kpi-value text-primary" id="kpiTotalFat">R$ 0,00</div>
                    <div class="small text-muted" id="kpiTotalLoc">0 locações</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--emerald);">
                    <div class="kpi-label">Melhor Mês (<span id="kpiMelhorNome">—</span>)</div>
                    <div class="kpi-value text-success" id="kpiMelhorFat">R$ 0,00</div>
                    <div class="small text-muted" id="kpiMelhorLoc">0 locações</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--red);">
                    <div class="kpi-label">Menor Mês (<span id="kpiPiorNome">—</span>)</div>
                    <div class="kpi-value text-danger" id="kpiPiorFat">R$ 0,00</div>
                    <div class="small text-muted" id="kpiPiorLoc">0 locações</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--amber);">
                    <div class="kpi-label">Média Mensal / Ticket</div>
                    <div class="kpi-value" style="color: var(--amber);" id="kpiMediaFat">R$ 0,00</div>
                    <div class="small text-muted" id="kpiTicket">Ticket médio: R$ 0,00</div>
                </div>
            </div>
        </div>

        <!-- Gráfico Faturamento x Locações -->
        <div class="panel-card mb-3">
            <div class="panel-header">
                <span><i class="bi bi-bar-chart-fill text-primary me-2"></i>Faturamento x Locações por Mês (<span id="lblAnoGraf"><?= $ano ?></span>)</span>
                <span class="badge rounded-pill bg-primary-subtle text-primary" id="badgeMesesAtivos">0 meses com movimento</span>
            </div>
            <div class="chart-box">
                <canvas id="chartEvolucao"></canvas>
            </div>
        </div>

        <!-- Tabela Detalhada Mês a Mês -->
        <div class="panel-card">
            <div class="panel-header">
                <span><i class="bi bi-calendar3 text-success me-2"></i>Detalhamento Mensal de <span id="lblAnoTab"><?= $ano ?></span></span>
                <span class="small text-muted fw-normal">Variação comparada ao mês anterior</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover month-table mb-0">
                    <thead>
                        <tr>
                            <th>Mês</th>
                            <th class="text-end">Faturamento</th>
                            <th class="text-center">Variação</th>
                            <th class="text-center">Locações</th>
                            <th class="text-end">Ticket Médio</th>
                            <th class="d-none d-md-table-cell" style="width: 180px;">Desempenho</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyMeses"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const initialData = <?= json_encode($initialData, JSON_UNESCAPED_UNICODE) ?>;
let chartEvolucao = null;

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

function renderizarDados(d) {
    document.getElementById('lblAnoHero').textContent = d.ano;
    document.getElementById('lblAnoGraf').textContent = d.ano;
    document.getElementById('lblAnoTab').textContent = d.ano;
    document.getElementById('badgeMesesAtivos').textContent = `${d.meses_ativos} ${d.meses_ativos === 1 ? 'mês' : 'meses'} com movimento`;

    document.getElementById('kpiTotalFat').textContent = fmtBRL(d.total_fat);
    document.getElementById('kpiTotalLoc').textContent = `${d.total_loc.toLocaleString('pt-BR')} locações no ano`;

    document.getElementById('kpiMelhorNome').textContent = d.melhor_mes;
    document.getElementById('kpiMelhorFat').textContent = fmtBRL(d.melhor_fat);
    document.getElementById('kpiMelhorLoc').textContent = `${d.melhor_loc.toLocaleString('pt-BR')} locações`;

    document.getElementById('kpiPiorNome').textContent = d.pior_mes;
    document.getElementById('kpiPiorFat').textContent = fmtBRL(d.pior_fat);
    document.getElementById('kpiPiorLoc').textContent = `${d.pior_loc.toLocaleString('pt-BR')} locações`;

    document.getElementById('kpiMediaFat').textContent = fmtBRL(d.media_mensal_fat);
    document.getElementById('kpiTicket').textContent = `Ticket: ${fmtBRL(d.ticket_medio)} • ${d.media_mensal_loc} loc/mês`;

    // Tabela
    const tbody = document.getElementById('tbodyMeses');
    if (!d.meses || !d.meses.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Nenhuma movimentação registrada neste ano.</td></tr>';
    } else {
        const maxFat = Math.max(1, d.melhor_fat);
        tbody.innerHTML = d.meses.map(m => {
            const pct = Math.min(100, (m.fat / maxFat) * 100);
            let badgeVar = '<span class="badge rounded-pill var-flat">—</span>';
            if (m.var !== null) {
                const cls = m.var > 0 ? 'var-up' : (m.var < 0 ? 'var-down' : 'var-flat');
                const seta = m.var > 0 ? '▲ +' : (m.var < 0 ? '▼ ' : '');
                badgeVar = `<span class="badge rounded-pill ${cls}">${seta}${Number(m.var).toFixed(1).replace('.', ',')}%</span>`;
            }
            const isMelhor = m.nome === d.melhor_mes && d.melhor_fat > 0;
            return `<tr>
                <td class="fw-bold">
                    ${m.nome}
                    ${isMelhor ? '<span class="badge rounded-pill bg-success-subtle text-success ms-1" style="font-size:0.68rem;">Top</span>' : ''}
                </td>
                <td class="text-end fw-bold text-primary">${fmtBRL(m.fat)}</td>
                <td class="text-center">${badgeVar}</td>
                <td class="text-center fw-semibold">${m.loc.toLocaleString('pt-BR')}</td>
                <td class="text-end text-muted">${fmtBRL(m.ticket)}</td>
                <td class="d-none d-md-table-cell">
                    <div class="progress-slim"><div style="width:${pct.toFixed(1)}%"></div></div>
                </td>
            </tr>`;
        }).join('');
    }

    // Gráfico Chart.js (Barras Faturamento + Linha Locações)
    const ctx = document.getElementById('chartEvolucao').getContext('2d');
    if (chartEvolucao) chartEvolucao.destroy();
    chartEvolucao = new Chart(ctx, {
        data: {
            labels: d.labels,
            datasets: [
                {
                    type: 'bar',
                    label: 'Faturamento (R$)',
                    data: d.serie_fat,
                    backgroundColor: 'rgba(37, 99, 235, 0.82)',
                    borderRadius: 7,
                    yAxisID: 'y'
                },
                {
                    type: 'line',
                    label: 'Locações',
                    data: d.serie_loc,
                    borderColor: '#10b981',
                    backgroundColor: '#10b981',
                    borderWidth: 2.5,
                    tension: 0.3,
                    pointRadius: 4,
                    yAxisID: 'y1'
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'top', labels: { usePointStyle: true, font: { weight: '600' } } },
                tooltip: {
                    backgroundColor: '#0f172a',
                    padding: 10,
                    callbacks: {
                        label: (c) => c.dataset.yAxisID === 'y'
                            ? ` Faturamento: ${fmtBRL(c.parsed.y)}`
                            : ` Locações: ${c.parsed.y}`
                    }
                }
            },
            scales: {
                x: { grid: { display: false } },
                y: {
                    beginAtZero: true,
                    position: 'left',
                    grid: { color: 'rgba(0,0,0,0.05)' },
                    ticks: {
                        callback: (v) => v >= 1000 ? 'R$ ' + (v / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + 'k' : 'R$ ' + v
                    }
                },
                y1: {
                    beginAtZero: true,
                    position: 'right',
                    grid: { drawOnChartArea: false },
                    ticks: { precision: 0 }
                }
            }
        }
    });
}

async function carregarAno(ano) {
    document.querySelectorAll('#yearChips .year-chip').forEach(b => b.classList.toggle('active', Number(b.dataset.ano) === Number(ano)));
    const container = document.getElementById('evolucao-container');
    container.style.opacity = '0.45';
    try {
        const resp = await fetch('EvolucaoVendas.php?ajax=1&ano=' + encodeURIComponent(ano));
        const json = await resp.json();
        renderizarDados(json);
    } catch (e) {
        alert('Erro ao carregar evolução anual.');
    } finally {
        container.style.opacity = '1';
    }
}

document.querySelectorAll('#yearChips .year-chip').forEach(btn => {
    btn.addEventListener('click', () => carregarAno(btn.dataset.ano));
});

renderizarDados(initialData);
</script>
</body>
</html>
