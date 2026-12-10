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

include 'carregaPrincipal.php';
include 'verificar_acesso.php';

$conexao = conectarAoBanco();
$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conexao, $paginaAtual);

function montarResumoPrincipal($conexao) {
    $idCaixa = obterIdCaixaAberto($conexao);
    if ($idCaixa) {
        $totalEntradas = (float)somarValorQuartoEConsumo($conexao, $idCaixa['id']);
        // Soma também vendas avulsas do caixa aberto (excluindo adiantamentos)
        $resAv = @$conexao->query("SELECT COALESCE(SUM(valortotal), 0) AS total FROM vendas_avulsas WHERE idcaixa = " . (int)$idCaixa['id'] . " AND COALESCE(tipo, '') != 'adiantamento'");
        if ($resAv && $rAv = $resAv->fetch_assoc()) {
            $totalEntradas += (float)$rAv['total'];
        }
        $saldoAbre = (float)obterSaldoAbre($conexao, $idCaixa['id']);
        $locacoes = (int)numeroLocacoes($conexao, $idCaixa['id']);
        $caixaAberto = true;
        $caixaId = (int)$idCaixa['id'];
        $horaAbreFmt = date('d/m/Y H:i', strtotime($idCaixa['horaabre']));
    } else {
        $totalEntradas = 0.0;
        $saldoAbre = 0.0;
        $locacoes = 0;
        $caixaAberto = false;
        $caixaId = 0;
        $horaAbreFmt = '--';
    }

    $status = obterStatusEContarRegistros($conexao);
    $totalQuartos = (int)$status['ocupado'] + (int)$status['livre'] + (int)$status['limpeza'] + (int)$status['manutencao'] + (int)$status['reservado'];
    $taxaOcupacao = $totalQuartos > 0 ? round(((int)$status['ocupado'] / $totalQuartos) * 100, 1) : 0.0;
    $ticketMedio = $locacoes > 0 ? round($totalEntradas / $locacoes, 2) : 0.0;

    return [
        'caixa_aberto' => $caixaAberto,
        'caixa_id' => $caixaId,
        'hora_abre' => $horaAbreFmt,
        'total_entradas' => round($totalEntradas, 2),
        'saldo_abre' => round($saldoAbre, 2),
        'locacoes' => $locacoes,
        'ticket_medio' => $ticketMedio,
        'status' => [
            'ocupado' => (int)$status['ocupado'],
            'livre' => (int)$status['livre'],
            'reservado' => (int)$status['reservado'],
            'manutencao' => (int)$status['manutencao'],
            'limpeza' => (int)$status['limpeza']
        ],
        'total_quartos' => $totalQuartos,
        'taxa_ocupacao' => $taxaOcupacao,
        'atualizado_em' => date('H:i:s')
    ];
}

// Endpoint AJAX para atualização ao vivo sem recarregar
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(montarResumoPrincipal($conexao), JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

$resumo = montarResumoPrincipal($conexao);
$conexao->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Motel Inteligente</title>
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
            --c-ocupado: #dc2626;
            --c-livre: #059669;
            --c-reservado: #2563eb;
            --c-manutencao: #64748b;
            --c-limpeza: #d97706;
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
        .live-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.7);
            animation: pulseDot 2s infinite;
        }
        @keyframes pulseDot {
            0% { box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.65); }
            70% { box-shadow: 0 0 0 7px rgba(34, 197, 94, 0); }
            100% { box-shadow: 0 0 0 0 rgba(34, 197, 94, 0); }
        }
        .caixa-tile {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            padding: 14px 16px;
            height: 100%;
        }
        .caixa-tile-label {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #94a3b8;
            font-weight: 700;
        }
        .caixa-tile-val {
            font-size: 1.38rem;
            font-weight: 800;
            margin-top: 4px;
            line-height: 1.2;
        }
        .section-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: 0 8px 22px -12px rgba(15, 23, 42, 0.1);
        }
        .occ-bar {
            height: 10px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
            display: flex;
        }
        .status-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            text-decoration: none !important;
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 15px;
            padding: 16px 14px;
            text-align: center;
            height: 100%;
            position: relative;
            overflow: hidden;
            transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
            box-shadow: 0 4px 12px -6px rgba(15, 23, 42, 0.08);
        }
        .status-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
        }
        .status-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 24px -10px rgba(15, 23, 42, 0.16);
        }
        .status-card.ocupado::before { background: var(--c-ocupado); }
        .status-card.livre::before { background: var(--c-livre); }
        .status-card.limpeza::before { background: var(--c-limpeza); }
        .status-card.reservado::before { background: var(--c-reservado); }
        .status-card.manutencao::before { background: var(--c-manutencao); }
        .status-card.painel {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            border-color: #0f172a;
            color: #fff;
        }
        .status-card.painel::before { background: linear-gradient(90deg, #3b82f6, #06b6d4); }
        .status-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            margin: 0 auto 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
        }
        .status-num {
            font-size: 2rem;
            font-weight: 800;
            line-height: 1.1;
        }
        .status-lbl {
            font-size: 0.76rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-top: 4px;
            color: var(--text-muted);
        }
        .status-card.painel .status-lbl { color: #cbd5e1; }
        .quick-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px 15px;
            border-radius: 13px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            text-decoration: none !important;
            color: #0f172a;
            transition: all 0.15s ease;
            height: 100%;
        }
        .quick-link:hover {
            background: #ffffff;
            border-color: #93c5fd;
            transform: translateY(-2px);
            box-shadow: 0 8px 18px -10px rgba(37, 99, 235, 0.25);
        }
        .quick-icon {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <!-- Topo + Card Caixa Atual Integrado -->
    <div class="hero-box mb-3">
        <!-- Linha 1: Marca, Filial, Status Ao Vivo e Ações -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <img src="imagens/iconeMI.png" alt="Logo" style="width: 38px; height: 38px; object-fit: contain; background: #fff; border-radius: 10px; padding: 3px;">
                <div>
                    <h5 class="mb-0 fw-bold">Motel <span class="text-info">Inteligente</span></h5>
                    <div class="small text-white-50 d-flex align-items-center gap-2">
                        <span class="live-dot"></span>
                        <span>Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong></span>
                        <span>•</span>
                        <span>Atualizado <strong class="text-white" id="lblAtualizado"><?= $resumo['atualizado_em'] ?></strong></span>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnAtualizar" onclick="atualizarDashboard(true)">
                    <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
                </button>
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-light rounded-pill px-3 dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-lightning-charge-fill text-warning me-1"></i> Ações
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3">
                        <li>
                            <a class="dropdown-item py-2 d-flex align-items-center gap-2" href="#" onclick="enviarAudio(event)">
                                <i class="bi bi-volume-up-fill text-primary"></i> Reproduzir Áudio na Recepção
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item py-2 d-flex align-items-center gap-2" href="AtualCaixa.php">
                                <i class="bi bi-receipt text-success"></i> Detalhes do Caixa Atual
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item py-2 d-flex align-items-center gap-2" href="quartos.php">
                                <i class="bi bi-grid-3x3-gap-fill text-info"></i> Abrir Painel de Quartos
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Linha 2: Caixa Atual -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-cash-coin fs-5 text-info"></i>
                <span class="fw-bold fs-6">Caixa Atual</span>
                <span id="badgeCaixaStatus" class="badge rounded-pill <?= $resumo['caixa_aberto'] ? 'bg-success' : 'bg-warning text-dark' ?>">
                    <?= $resumo['caixa_aberto'] ? ('ABERTO #' . $resumo['caixa_id']) : 'FECHADO' ?>
                </span>
            </div>
            <a href="AtualCaixa.php" class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold">
                <i class="bi bi-eye me-1"></i> Ver Caixa Completo
            </a>
        </div>

        <div class="row g-2 g-md-3">
            <div class="col-6 col-md-3">
                <div class="caixa-tile">
                    <div class="caixa-tile-label">Total Entradas</div>
                    <div class="caixa-tile-val text-success" id="valEntradas">R$ <?= number_format($resumo['total_entradas'], 2, ',', '.') ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="caixa-tile">
                    <div class="caixa-tile-label">Hospedagens</div>
                    <div class="caixa-tile-val text-info" id="valLocacoes"><?= $resumo['locacoes'] ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="caixa-tile">
                    <div class="caixa-tile-label">Ticket Médio</div>
                    <div class="caixa-tile-val text-white" id="valTicket">R$ <?= number_format($resumo['ticket_medio'], 2, ',', '.') ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="caixa-tile">
                    <div class="caixa-tile-label">Abertura</div>
                    <div class="caixa-tile-val fs-6 text-white-50 pt-1" id="valAbertura"><?= htmlspecialchars($resumo['hora_abre']) ?></div>
                </div>
            </div>
        </div>

        <div id="alertaSemCaixa" class="mt-3 p-2 rounded-3 bg-warning bg-opacity-10 border border-warning border-opacity-25 text-warning text-center small fw-semibold <?= $resumo['caixa_aberto'] ? 'd-none' : '' ?>">
            <i class="bi bi-exclamation-triangle-fill me-1"></i> Nenhum caixa está aberto no momento.
        </div>
    </div>

    <!-- Situação dos Quartos -->
    <div class="section-card mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <div>
                <h5 class="fw-bold mb-0">Situação dos Quartos</h5>
                <div class="small text-muted">Toque em qualquer status para abrir o painel já filtrado</div>
            </div>
            <div class="text-end">
                <span class="badge rounded-pill bg-danger-subtle text-danger fw-bold px-3 py-2" id="lblOcupacao">
                    <?= number_format($resumo['taxa_ocupacao'], 0) ?>% ocupado (<?= $resumo['status']['ocupado'] ?>/<?= $resumo['total_quartos'] ?>)
                </span>
            </div>
        </div>

        <!-- Barra proporcional de status -->
        <div class="occ-bar mb-3" id="barraOcupacao">
            <?php
            $totQ = max(1, $resumo['total_quartos']);
            $wOcu = ($resumo['status']['ocupado'] / $totQ) * 100;
            $wLiv = ($resumo['status']['livre'] / $totQ) * 100;
            $wLim = ($resumo['status']['limpeza'] / $totQ) * 100;
            $wRes = ($resumo['status']['reservado'] / $totQ) * 100;
            $wMan = ($resumo['status']['manutencao'] / $totQ) * 100;
            ?>
            <div style="width:<?= $wOcu ?>%;background:var(--c-ocupado);" title="Ocupados"></div>
            <div style="width:<?= $wLiv ?>%;background:var(--c-livre);" title="Disponíveis"></div>
            <div style="width:<?= $wLim ?>%;background:var(--c-limpeza);" title="Limpeza"></div>
            <div style="width:<?= $wRes ?>%;background:var(--c-reservado);" title="Reservados"></div>
            <div style="width:<?= $wMan ?>%;background:var(--c-manutencao);" title="Manutenção"></div>
        </div>

        <div class="row row-cols-2 row-cols-md-3 row-cols-lg-6 g-2 g-md-3">
            <div class="col">
                <a href="quartos.php?filtro=ocupado" class="status-card ocupado">
                    <div class="status-icon" style="background:#fee2e2;color:#dc2626;"><i class="bi bi-door-closed-fill"></i></div>
                    <div class="status-num text-danger" id="ocupados"><?= $resumo['status']['ocupado'] ?></div>
                    <div class="status-lbl">Ocupados</div>
                </a>
            </div>
            <div class="col">
                <a href="quartos.php?filtro=livre" class="status-card livre">
                    <div class="status-icon" style="background:#dcfce7;color:#059669;"><i class="bi bi-door-open-fill"></i></div>
                    <div class="status-num text-success" id="disponiveis"><?= $resumo['status']['livre'] ?></div>
                    <div class="status-lbl">Disponíveis</div>
                </a>
            </div>
            <div class="col">
                <a href="quartos.php?filtro=limpeza" class="status-card limpeza">
                    <div class="status-icon" style="background:#fef3c7;color:#d97706;"><i class="bi bi-stars"></i></div>
                    <div class="status-num text-warning" id="limpeza"><?= $resumo['status']['limpeza'] ?></div>
                    <div class="status-lbl">Limpeza</div>
                </a>
            </div>
            <div class="col">
                <a href="quartos.php?filtro=reservado" class="status-card reservado">
                    <div class="status-icon" style="background:#dbeafe;color:#2563eb;"><i class="bi bi-bookmark-check-fill"></i></div>
                    <div class="status-num text-primary" id="reservados"><?= $resumo['status']['reservado'] ?></div>
                    <div class="status-lbl">Reservados</div>
                </a>
            </div>
            <div class="col">
                <a href="quartos.php?filtro=manutencao" class="status-card manutencao">
                    <div class="status-icon" style="background:#f1f5f9;color:#475569;"><i class="bi bi-tools"></i></div>
                    <div class="status-num text-secondary" id="manutencao"><?= $resumo['status']['manutencao'] ?></div>
                    <div class="status-lbl">Manutenção</div>
                </a>
            </div>
            <div class="col">
                <a href="quartos.php" class="status-card painel">
                    <div class="status-icon" style="background:rgba(255,255,255,0.12);color:#fff;"><i class="bi bi-grid-3x3-gap-fill"></i></div>
                    <div class="status-num text-white"><i class="bi bi-arrow-right-short"></i></div>
                    <div class="status-lbl">Abrir Painel</div>
                </a>
            </div>
        </div>
    </div>

    <!-- Atalhos Rápidos de Gestão -->
    <div class="section-card">
        <div class="fw-bold mb-3 small text-uppercase text-muted" style="letter-spacing:0.6px;">Acesso Rápido</div>
        <div class="row g-2 g-md-3">
            <div class="col-6 col-lg-3">
                <a href="Consultas.php" class="quick-link">
                    <span class="quick-icon" style="background:#dbeafe;color:#1d4ed8;"><i class="bi bi-search"></i></span>
                    <span>
                        <div class="fw-bold small">Produtos &amp; Locações</div>
                        <div class="text-muted" style="font-size:0.74rem;">Filtros e histórico</div>
                    </span>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="FluxoCaixa.php" class="quick-link">
                    <span class="quick-icon" style="background:#dcfce7;color:#15803d;"><i class="bi bi-wallet2"></i></span>
                    <span>
                        <div class="fw-bold small">Fluxo de Caixa</div>
                        <div class="text-muted" style="font-size:0.74rem;">Entradas e despesas</div>
                    </span>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="performance.php" class="quick-link">
                    <span class="quick-icon" style="background:#ede9fe;color:#6d28d9;"><i class="bi bi-lightning-charge-fill"></i></span>
                    <span>
                        <div class="fw-bold small">Lucratividade &amp; IA</div>
                        <div class="text-muted" style="font-size:0.74rem;">RevPAR e previsão</div>
                    </span>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a href="Dre.php" class="quick-link">
                    <span class="quick-icon" style="background:#fef3c7;color:#b45309;"><i class="bi bi-file-earmark-bar-graph"></i></span>
                    <span>
                        <div class="fw-bold small">DRE Gerencial</div>
                        <div class="text-muted" style="font-size:0.74rem;">Fechamento mensal</div>
                    </span>
                </a>
            </div>
        </div>
    </div>

</div>

<!-- Toast flutuante -->
<div class="position-fixed top-0 start-50 translate-middle-x p-3" style="z-index: 1080;" id="toastZone"></div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

function mostrarToast(msg, tipo = 'success') {
    const zone = document.getElementById('toastZone');
    const el = document.createElement('div');
    el.className = `alert alert-${tipo} shadow-lg border-0 rounded-pill px-4 py-2 small fw-semibold mb-2`;
    el.innerHTML = `<i class="bi bi-check-circle-fill me-2"></i>${msg}`;
    zone.appendChild(el);
    setTimeout(() => el.remove(), 3200);
}

async function enviarAudio(e) {
    e.preventDefault();
    try {
        await fetch('requisicao.php?dados=' + encodeURIComponent('reproduzir 1'), { credentials: 'same-origin' });
        mostrarToast('Comando de áudio enviado para a recepção!');
    } catch (err) {
        mostrarToast('Erro ao enviar comando de áudio.', 'danger');
    }
}

async function atualizarDashboard(manual = false) {
    const btn = document.getElementById('btnAtualizar');
    if (manual && btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...';
    }
    try {
        const d = await fetch('principal.php?ajax=1', { credentials: 'same-origin' }).then(r => r.json());
        document.getElementById('lblAtualizado').textContent = d.atualizado_em;
        document.getElementById('valEntradas').textContent = fmtBRL(d.total_entradas);
        document.getElementById('valLocacoes').textContent = d.locacoes;
        document.getElementById('valTicket').textContent = fmtBRL(d.ticket_medio);
        document.getElementById('valAbertura').textContent = d.hora_abre;

        const badge = document.getElementById('badgeCaixaStatus');
        badge.className = 'badge rounded-pill ' + (d.caixa_aberto ? 'bg-success' : 'bg-warning text-dark');
        badge.textContent = d.caixa_aberto ? ('ABERTO #' + d.caixa_id) : 'FECHADO';
        document.getElementById('alertaSemCaixa').classList.toggle('d-none', d.caixa_aberto);

        document.getElementById('ocupados').textContent = d.status.ocupado;
        document.getElementById('disponiveis').textContent = d.status.livre;
        document.getElementById('limpeza').textContent = d.status.limpeza;
        document.getElementById('reservados').textContent = d.status.reservado;
        document.getElementById('manutencao').textContent = d.status.manutencao;
        document.getElementById('lblOcupacao').textContent = `${Math.round(d.taxa_ocupacao)}% ocupado (${d.status.ocupado}/${d.total_quartos})`;

        const tot = Math.max(1, d.total_quartos);
        document.getElementById('barraOcupacao').innerHTML = `
            <div style="width:${(d.status.ocupado / tot * 100)}%;background:var(--c-ocupado);"></div>
            <div style="width:${(d.status.livre / tot * 100)}%;background:var(--c-livre);"></div>
            <div style="width:${(d.status.limpeza / tot * 100)}%;background:var(--c-limpeza);"></div>
            <div style="width:${(d.status.reservado / tot * 100)}%;background:var(--c-reservado);"></div>
            <div style="width:${(d.status.manutencao / tot * 100)}%;background:var(--c-manutencao);"></div>
        `;
    } catch (e) {
        if (manual) mostrarToast('Não foi possível atualizar agora.', 'warning');
    } finally {
        if (manual && btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Atualizar';
        }
    }
}

// Auto-atualiza silenciosamente a cada 20s enquanto a aba estiver visível
setInterval(() => {
    if (!document.hidden) atualizarDashboard(false);
}, 20000);
</script>
</body>
</html>
