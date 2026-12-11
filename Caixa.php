<?php
date_default_timezone_set('America/Sao_Paulo');
include 'carregaCaixa.php';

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

include 'verificar_acesso.php';
$conn = conectarAoBanco();
$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conn, $paginaAtual);
verificarCargoUsuario(['admin', 'gerente']);
$conn->close();

$dadosCaixa = carregarDadosCaixa();

// Endpoint AJAX para atualização instantânea sem recarregar
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dadosCaixa, JSON_UNESCAPED_UNICODE);
    exit;
}

$erro = !empty($dadosCaixa['erro']);
$mensagemErro = $erro ? ("Erro ao carregar os dados do caixa: " . ($dadosCaixa['mensagem'] ?? '')) : '';

$mediaConsumo = (float)($dadosCaixa['mediaConsumo'] ?? 0);
$mediaQuartos = (float)($dadosCaixa['mediaQuartos'] ?? 0);
$ticketMedio = (float)($dadosCaixa['ticketMedio'] ?? 0);
$medDiariaValor = (float)($dadosCaixa['medDiariaValor'] ?? 0);
$medDiariaNum = (float)($dadosCaixa['medDiariaNum'] ?? 0);
$prevLoca = (float)($dadosCaixa['prevLoca'] ?? 0);
$prevFatura = (float)($dadosCaixa['prevFatura'] ?? 0);
$faturamentoAtual = (float)($dadosCaixa['faturamentoAtual'] ?? 0);
$numLocacoes = (int)($dadosCaixa['numLocacoes'] ?? 0);
$quantidadeCaixas = (int)($dadosCaixa['quantidadeCaixas'] ?? 0);
$diaAtual = (int)($dadosCaixa['diaAtual'] ?? date('j'));
$diasNoMes = max(1, (int)($dadosCaixa['diasNoMes'] ?? date('t')));
$pctMes = min(100, round(($diaAtual / $diasNoMes) * 100));
$atualizadoEm = $dadosCaixa['atualizadoEm'] ?? date('H:i:s');

$mesesPt = [
    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
    5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'
];
$mesAnoLabel = $mesesPt[(int)date('n')] . ' de ' . date('Y');

function formatarMoeda($valor) {
    return 'R$ ' . number_format((float)$valor, 2, ',', '.');
}
function formatarNumero($valor) {
    return number_format((float)$valor, 0, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel de Caixa - <?= htmlspecialchars(ucfirst($filial)) ?></title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-page: #f4f7fb;
            --card-bg: #ffffff;
            --card-border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
        }
        .main-container {
            max-width: 1180px;
            margin: 0 auto;
        }
        .hero-box {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            border-radius: 18px;
            padding: 20px 24px;
            box-shadow: 0 14px 32px -14px rgba(15, 23, 42, 0.42);
        }
        .hero-tile {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.09);
            border-radius: 14px;
            padding: 14px 16px;
            height: 100%;
        }
        .hero-tile-highlight {
            background: linear-gradient(135deg, rgba(37, 99, 235, 0.28) 0%, rgba(16, 185, 129, 0.18) 100%);
            border: 1px solid rgba(96, 165, 250, 0.35);
        }
        .hero-tile-label {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #94a3b8;
            font-weight: 700;
        }
        .hero-tile-val {
            font-size: 1.45rem;
            font-weight: 800;
            margin-top: 4px;
            line-height: 1.2;
        }
        .hero-tile-sub {
            font-size: 0.76rem;
            color: #cbd5e1;
            margin-top: 4px;
        }
        .month-progress-wrap {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 12px;
            padding: 10px 14px;
        }
        .month-progress-bar {
            height: 7px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.12);
            overflow: hidden;
        }
        .month-progress-fill {
            height: 100%;
            border-radius: 999px;
            background: linear-gradient(90deg, #3b82f6 0%, #10b981 100%);
            transition: width 0.35s ease;
        }
        .section-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: 0 8px 22px -12px rgba(15, 23, 42, 0.1);
        }
        .metric-card {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 15px 16px;
            height: 100%;
            position: relative;
            overflow: hidden;
            transition: transform 0.16s ease, box-shadow 0.16s ease;
            box-shadow: 0 4px 12px -8px rgba(15, 23, 42, 0.12);
        }
        .metric-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 3.5px;
            background: var(--accent, #2563eb);
        }
        .metric-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 22px -12px rgba(15, 23, 42, 0.2);
        }
        .metric-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            flex-shrink: 0;
        }
        .metric-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--text-muted);
        }
        .metric-val {
            font-size: 1.35rem;
            font-weight: 800;
            line-height: 1.2;
            margin-top: 4px;
            color: var(--text-main);
        }
        .metric-hint {
            font-size: 0.74rem;
            color: #94a3b8;
            margin-top: 3px;
        }
        @media (max-width: 576px) {
            .hero-box { padding: 16px; border-radius: 15px; }
            .hero-tile { padding: 11px 12px; }
            .hero-tile-val { font-size: 1.2rem; }
            .section-card { padding: 14px; }
            .metric-card { padding: 12px; }
            .metric-val { font-size: 1.15rem; }
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <?php if ($erro): ?>
        <div class="alert alert-danger rounded-4 border-0 shadow-sm mb-3">
            <i class="bi bi-exclamation-octagon-fill me-2"></i><?= htmlspecialchars($mensagemErro) ?>
        </div>
    <?php endif; ?>

    <!-- Hero: Projeção e Realizado do Mês -->
    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:38px;height:38px;background:rgba(59,130,246,0.2);color:#60a5fa;">
                    <i class="bi bi-cash-stack fs-5"></i>
                </div>
                <div>
                    <h5 class="mb-0 fw-bold">Painel de Caixa</h5>
                    <div class="small text-white-50">
                        <strong class="text-white"><?= htmlspecialchars($mesAnoLabel) ?></strong>
                        <span class="mx-1">•</span>
                        Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong>
                        <span class="mx-1">•</span>
                        <span id="lblAtualizado"><?= htmlspecialchars($atualizadoEm) ?></span>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnAtualizar" onclick="atualizarCaixa()">
                    <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
                </button>
                <a href="AtualCaixa.php" class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold">
                    <i class="bi bi-receipt me-1"></i> Caixa Atual
                </a>
                <a href="ExtratoDiario.php" class="btn btn-sm btn-outline-light rounded-pill px-3">
                    <i class="bi bi-calendar3 me-1"></i> Extrato
                </a>
            </div>
        </div>

        <!-- 4 Tiles: Projeção + Realizado -->
        <div class="row g-2 g-md-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="hero-tile hero-tile-highlight">
                    <div class="hero-tile-label"><i class="bi bi-graph-up-arrow me-1 text-info"></i>Previsão Mês</div>
                    <div class="hero-tile-val text-white" id="valPrevFatura"><?= formatarMoeda($prevFatura) ?></div>
                    <div class="hero-tile-sub">Projeção para <?= $diasNoMes ?> dias</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="hero-tile">
                    <div class="hero-tile-label"><i class="bi bi-door-closed me-1 text-info"></i>Prev. Hospedagens</div>
                    <div class="hero-tile-val text-info" id="valPrevLoca"><?= formatarNumero($prevLoca) ?></div>
                    <div class="hero-tile-sub">No ritmo atual do mês</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Faturado até Hoje</div>
                    <div class="hero-tile-val text-success" id="valFaturadoAtual"><?= formatarMoeda($faturamentoAtual) ?></div>
                    <div class="hero-tile-sub" id="lblQtdCaixas"><?= $quantidadeCaixas ?> caixa(s) no mês</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Hospedagens no Mês</div>
                    <div class="hero-tile-val text-white" id="valNumLocacoes"><?= formatarNumero($numLocacoes) ?></div>
                    <div class="hero-tile-sub">Acumulado até o dia <?= $diaAtual ?></div>
                </div>
            </div>
        </div>

        <!-- Barra de Progresso do Mês -->
        <div class="month-progress-wrap">
            <div class="d-flex justify-content-between align-items-center small mb-1">
                <span class="text-white-50">Avanço do mês</span>
                <span class="fw-semibold text-white">Dia <?= $diaAtual ?> de <?= $diasNoMes ?> (<?= $pctMes ?>%)</span>
            </div>
            <div class="month-progress-bar">
                <div class="month-progress-fill" style="width: <?= $pctMes ?>%;"></div>
            </div>
        </div>
    </div>

    <!-- Métricas do Mês -->
    <div class="section-card">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h6 class="fw-bold mb-0">Métricas e Médias do Mês</h6>
                <div class="small text-muted">Indicadores calculados sobre os caixas de <?= htmlspecialchars($mesAnoLabel) ?></div>
            </div>
        </div>

        <div class="row g-2 g-md-3">
            <div class="col-6 col-md-4">
                <div class="metric-card" style="--accent:#2563eb;">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label">Média Hospedagem</div>
                            <div class="metric-val text-primary" id="valMediaQuartos"><?= formatarMoeda($mediaQuartos) ?></div>
                            <div class="metric-hint">Valor médio por suíte</div>
                        </div>
                        <div class="metric-icon" style="background:#dbeafe;color:#2563eb;">
                            <i class="bi bi-house-door-fill"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-4">
                <div class="metric-card" style="--accent:#059669;">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label">Média Consumo</div>
                            <div class="metric-val text-success" id="valMediaConsumo"><?= formatarMoeda($mediaConsumo) ?></div>
                            <div class="metric-hint">Consumo médio por locação</div>
                        </div>
                        <div class="metric-icon" style="background:#dcfce7;color:#059669;">
                            <i class="bi bi-bag-fill"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-4">
                <div class="metric-card" style="--accent:#d97706;">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label">Ticket Médio</div>
                            <div class="metric-val" style="color:#b45309;" id="valTicketMedio"><?= formatarMoeda($ticketMedio) ?></div>
                            <div class="metric-hint">Hospedagem + consumo</div>
                        </div>
                        <div class="metric-icon" style="background:#fef3c7;color:#d97706;">
                            <i class="bi bi-ticket-perforated-fill"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-6">
                <div class="metric-card" style="--accent:#0891b2;">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label">Média Diária (Valor)</div>
                            <div class="metric-val" style="color:#0e7490;" id="valMedDiariaValor"><?= formatarMoeda($medDiariaValor) ?></div>
                            <div class="metric-hint">Faturamento médio por dia do mês</div>
                        </div>
                        <div class="metric-icon" style="background:#cffafe;color:#0891b2;">
                            <i class="bi bi-calendar-day-fill"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-md-6">
                <div class="metric-card" style="--accent:#6366f1;">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label">Média Diária (Hospedagens)</div>
                            <div class="metric-val" style="color:#4f46e5;" id="valMedDiariaNum"><?= number_format($medDiariaNum, 1, ',', '.') ?></div>
                            <div class="metric-hint">Média de locações por dia no mês</div>
                        </div>
                        <div class="metric-icon" style="background:#e0e7ff;color:#4f46e5;">
                            <i class="bi bi-people-fill"></i>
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
const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const fmtInt = (v) => Math.round(Number(v) || 0).toLocaleString('pt-BR');

async function atualizarCaixa() {
    const btn = document.getElementById('btnAtualizar');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...';
    }
    try {
        const d = await fetch('Caixa.php?ajax=1', { credentials: 'same-origin' }).then(r => r.json());
        if (d.erro) return;
        document.getElementById('valPrevFatura').textContent = fmtBRL(d.prevFatura);
        document.getElementById('valPrevLoca').textContent = fmtInt(d.prevLoca);
        document.getElementById('valFaturadoAtual').textContent = fmtBRL(d.faturamentoAtual);
        document.getElementById('valNumLocacoes').textContent = fmtInt(d.numLocacoes);
        document.getElementById('lblQtdCaixas').textContent = `${d.quantidadeCaixas || 0} caixa(s) no mês`;
        document.getElementById('valMediaQuartos').textContent = fmtBRL(d.mediaQuartos);
        document.getElementById('valMediaConsumo').textContent = fmtBRL(d.mediaConsumo);
        document.getElementById('valTicketMedio').textContent = fmtBRL(d.ticketMedio);
        document.getElementById('valMedDiariaValor').textContent = fmtBRL(d.medDiariaValor);
        document.getElementById('valMedDiariaNum').textContent = (Number(d.medDiariaNum) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
        if (d.atualizadoEm) document.getElementById('lblAtualizado').textContent = d.atualizadoEm;
    } catch (e) {
        console.error(e);
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Atualizar';
        }
    }
}
</script>
</body>
</html>
