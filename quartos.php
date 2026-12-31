<?php
date_default_timezone_set('America/Sao_Paulo');

if (!isset($_COOKIE['usuario_cargo']) || !isset($_COOKIE['usuario_filial'])) {
    header("Location: index.php");
    exit();
}

$cargo = $_COOKIE['usuario_cargo'];
$filial = $_COOKIE['usuario_filial'];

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
include 'verificar_acesso.php';

$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conexao, $paginaAtual);

function carregarListaQuartos($conexao) {
    // Carrega reservas próximas (nas próximas 12h ou iniciadas há até 2h) por quarto para alertar antes de liberar
    $reservasPorQuarto = [];
    $resRes = @mysqli_query($conexao, "
        SELECT CAST(numero_quarto AS UNSIGNED) AS nq, data_entrada, horario_entrada, valor_pago, observacao
        FROM reservas
        WHERE TIMESTAMP(data_entrada, horario_entrada) >= DATE_SUB(NOW(), INTERVAL 2 HOUR)
          AND TIMESTAMP(data_entrada, horario_entrada) <= DATE_ADD(NOW(), INTERVAL 12 HOUR)
        ORDER BY data_entrada ASC, horario_entrada ASC
    ");
    if ($resRes) {
        while ($rr = mysqli_fetch_assoc($resRes)) {
            $nq = (int)$rr['nq'];
            if (!isset($reservasPorQuarto[$nq])) {
                $reservasPorQuarto[$nq] = [
                    'data' => !empty($rr['data_entrada']) ? date('d/m/Y', strtotime($rr['data_entrada'])) : '',
                    'hora' => substr((string)($rr['horario_entrada'] ?? ''), 0, 5),
                    'valor_pago' => $rr['valor_pago'] ?? '',
                    'obs' => $rr['observacao'] ?? ''
                ];
            }
        }
    }

    $quartos = [];
    $sql = "
        SELECT s.numeroquarto, s.atualquarto, s.horastatus,
               COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto
        FROM status s
        LEFT JOIN quartos q ON s.numeroquarto = q.numeroquarto
        ORDER BY s.numeroquarto ASC
    ";
    $res = mysqli_query($conexao, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $ts = !empty($row['horastatus']) ? strtotime($row['horastatus']) : 0;
            $statusRaw = (string)$row['atualquarto'];
            $grupo = match ($statusRaw) {
                'livre' => 'livre',
                'limpeza' => 'limpeza',
                'manutencao' => 'manutencao',
                'reservado' => 'reservado',
                'ocupado-pernoite' => 'pernoite',
                default => 'ocupado',
            };
            $numInt = (int)$row['numeroquarto'];
            $quartos[] = [
                'num' => $numInt,
                'tipo' => $row['tipoquarto'],
                'status' => $statusRaw,
                'grupo' => $grupo,
                'ts' => $ts,
                'hora' => $ts ? date('d/m H:i', $ts) : '—',
                'reserva' => $reservasPorQuarto[$numInt] ?? null
            ];
        }
    }
    return [
        'quartos' => $quartos,
        'atualizado_em' => date('H:i:s'),
        'agora_ts' => time()
    ];
}

// Endpoint AJAX ao vivo (sem tela branca de "Recarregando..."!)
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(carregarListaQuartos($conexao), JSON_UNESCAPED_UNICODE);
    mysqli_close($conexao);
    exit;
}

$initialData = carregarListaQuartos($conexao);
$mi_metas_ativo = ($filial === 'venus');
try {
    $resTabMetas = $conexao->query("SHOW TABLES LIKE 'metas_comissao_config'");
    if ($resTabMetas && $resTabMetas->num_rows > 0) {
        $resMetasAtivo = $conexao->query("SELECT ativo FROM metas_comissao_config WHERE id = 1 LIMIT 1");
        if ($resMetasAtivo && $rowMetasAtivo = $resMetasAtivo->fetch_assoc()) {
            $mi_metas_ativo = ((int)$rowMetasAtivo['ativo'] === 1);
        }
    }
} catch (\Throwable $e) {
    // Tabela ainda não criada nesta filial: mantém padrão seguro sem travar quartos.php
}
mysqli_close($conexao);
$filtroInicial = $_GET['filtro'] ?? 'todos';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel de Quartos - Motel Inteligente</title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-page: #f4f7fb;
            --card-border: #e2e8f0;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-page);
            color: #0f172a;
        }
        .main-container {
            max-width: 1280px;
            margin: 0 auto;
        }
        .page-hero {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            border-radius: 16px;
            padding: 18px 22px;
            box-shadow: 0 12px 28px -12px rgba(15, 23, 42, 0.38);
        }
        .live-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #22c55e;
            animation: pulseDot 2s infinite;
        }
        @keyframes pulseDot {
            0% { box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.65); }
            70% { box-shadow: 0 0 0 7px rgba(34, 197, 94, 0); }
            100% { box-shadow: 0 0 0 0 rgba(34, 197, 94, 0); }
        }
        .filter-bar {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 12px 16px;
            box-shadow: 0 6px 18px -10px rgba(15, 23, 42, 0.08);
        }
        .status-chip {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
            font-weight: 700;
            font-size: 0.78rem;
            border-radius: 999px;
            padding: 6px 13px;
            transition: all 0.14s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .status-chip:hover { background: #e2e8f0; color: #0f172a; }
        .status-chip.active { background: #0f172a; border-color: #0f172a; color: #fff; }
        .status-chip .chip-cnt {
            padding: 1px 6px;
            border-radius: 999px;
            font-size: 0.7rem;
            background: rgba(15, 23, 42, 0.09);
        }
        .status-chip.active .chip-cnt { background: rgba(255, 255, 255, 0.22); }

        /* Card de Quarto Premium (inspirado na TelaPrincipal moderna) */
        .suite-card {
            border-radius: 16px;
            overflow: hidden;
            cursor: pointer;
            transition: transform 0.18s ease, box-shadow 0.18s ease;
            box-shadow: 0 8px 20px -10px rgba(15, 23, 42, 0.22);
            display: flex;
            flex-direction: column;
            height: 100%;
            border: 2px solid transparent;
            position: relative;
        }
        .suite-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 14px 28px -10px rgba(15, 23, 42, 0.32);
        }
        .suite-card.livre { background: linear-gradient(155deg, #16a34a 0%, #15803d 100%); color: #fff; }
        .suite-card.ocupado { background: linear-gradient(155deg, #ef4444 0%, #b91c1c 100%); color: #fff; }
        .suite-card.pernoite { background: linear-gradient(155deg, #c026d3 0%, #86198f 100%); color: #fff; }
        .suite-card.limpeza { background: linear-gradient(155deg, #facc15 0%, #eab308 100%); color: #0f172a; }
        .suite-card.limpeza.limpeza-atrasada {
            background: linear-gradient(155deg, #fb923c 0%, #ea580c 100%);
            color: #fff;
            border-color: #dc2626;
            animation: pulseLimpeza 2.2s infinite;
        }
        @keyframes pulseLimpeza {
            0% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.55); }
            70% { box-shadow: 0 0 0 8px rgba(220, 38, 38, 0); }
            100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); }
        }
        .badge-limpeza-atraso {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-top: 5px;
            padding: 2px 8px;
            border-radius: 999px;
            background: #dc2626;
            color: #fff;
            font-size: 0.66rem;
            font-weight: 800;
            letter-spacing: 0.3px;
            text-transform: uppercase;
        }
        .suite-card.manutencao { background: linear-gradient(155deg, #64748b 0%, #475569 100%); color: #fff; }
        .suite-card.reservado { background: linear-gradient(155deg, #2563eb 0%, #1d4ed8 100%); color: #fff; }

        .suite-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 10px 6px 10px;
            background: rgba(0, 0, 0, 0.12);
        }
        .suite-card.limpeza .suite-head { background: rgba(0, 0, 0, 0.08); }
        .suite-num {
            font-size: 1.32rem;
            font-weight: 800;
            line-height: 1;
        }
        .suite-tipo {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            opacity: 0.9;
            max-width: 96px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .suite-body {
            padding: 9px 10px 6px 10px;
            text-align: center;
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }
        .suite-status-lbl {
            font-size: 0.82rem;
            font-weight: 800;
            letter-spacing: 0.4px;
            text-transform: uppercase;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .suite-tempo {
            font-size: 0.72rem;
            font-weight: 600;
            opacity: 0.9;
            margin-top: 2px;
        }
        .suite-foot {
            padding: 6px 8px 8px 8px;
        }
        .btn-suite-acao {
            width: 100%;
            border: none;
            border-radius: 9px;
            padding: 5px 8px;
            font-size: 0.76rem;
            font-weight: 700;
            background: rgba(15, 23, 42, 0.28);
            color: #fff;
            transition: background 0.14s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }
        .btn-suite-acao:hover { background: rgba(15, 23, 42, 0.46); }
        .suite-card.limpeza .btn-suite-acao {
            background: rgba(15, 23, 42, 0.82);
            color: #fff;
        }
        .gate-btn {
            border-radius: 12px;
            font-weight: 700;
            padding: 8px 16px;
            font-size: 0.84rem;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        .modal-action-btn {
            border-radius: 12px;
            padding: 12px 16px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <?php include 'widget_pacotes_pendentes.php'; ?>

    <!-- Hero Header + Portões Entrada/Saída -->
    <div class="page-hero mb-3">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-grid-3x3-gap-fill fs-4 text-info"></i>
                    <h4 class="mb-0 fw-bold">Painel de Quartos</h4>
                    <span class="badge bg-primary text-uppercase ms-1"><?= htmlspecialchars($filial) ?></span>
                </div>
                <div class="small text-white-50 d-flex align-items-center gap-2">
                    <span class="live-dot"></span>
                    <span>Ao vivo • Atualizado às <strong class="text-white" id="lblAtualizado"><?= $initialData['atualizado_em'] ?></strong></span>
                    <?php if ($cargo !== 'comum'): ?>
                        <span class="d-none d-sm-inline">• Toque no quarto para ver detalhes</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-success gate-btn shadow-sm" onclick="acionarPortao('entrada')">
                    <i class="bi bi-arrow-up-circle-fill"></i> Portão Entrada
                </button>
                <button type="button" class="btn btn-danger gate-btn shadow-sm" onclick="acionarPortao('saida')">
                    <i class="bi bi-arrow-down-circle-fill"></i> Portão Saída
                </button>
                <button type="button" class="btn btn-outline-light gate-btn" id="btnAtualizar" onclick="atualizarQuartos(true)">
                    <i class="bi bi-arrow-clockwise"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- Barra de Filtros Rápidos -->
    <div class="filter-bar mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap gap-2" id="filtroChips">
            <button type="button" class="status-chip" data-filtro="todos">Todos <span class="chip-cnt" id="cntTodos">0</span></button>
            <button type="button" class="status-chip" data-filtro="ocupado">Ocupados <span class="chip-cnt" id="cntOcupado">0</span></button>
            <button type="button" class="status-chip" data-filtro="livre">Livres <span class="chip-cnt" id="cntLivre">0</span></button>
            <button type="button" class="status-chip" data-filtro="limpeza">Limpeza <span class="chip-cnt" id="cntLimpeza">0</span></button>
            <button type="button" class="status-chip" data-filtro="reservado">Reservados <span class="chip-cnt" id="cntReservado">0</span></button>
            <button type="button" class="status-chip" data-filtro="manutencao">Manutenção <span class="chip-cnt" id="cntManutencao">0</span></button>
        </div>
        <div class="small text-muted fw-semibold d-none d-lg-block" id="lblMostrando"></div>
    </div>

    <!-- Banner de Alerta de Limpeza Atrasada (> 25 min) -->
    <div id="alertaLimpezaBanner" class="alert alert-warning border-warning-subtle rounded-4 shadow-sm d-none mb-3 py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2" style="background:#fff7ed;border-color:#fdba74 !important;color:#9a3412;">
        <div class="d-flex align-items-center gap-2 small fw-semibold">
            <i class="bi bi-exclamation-triangle-fill text-danger fs-5"></i>
            <span id="alertaLimpezaTexto"></span>
        </div>
        <button type="button" class="btn btn-sm btn-danger rounded-pill px-3 fw-semibold" onclick="filtroAtual='limpeza'; renderizarQuartos();">
            Ver Limpeza
        </button>
    </div>

    <!-- Grid de Quartos (Renderizado dinamicamente + atualizado via AJAX) -->
    <div class="row row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-5 row-cols-xl-6 g-3" id="gridQuartos"></div>

    <?php if ($cargo === 'comum'): ?>
        <div class="text-center mt-4 mb-3">
            <button onclick="window.location.href='index.php'" class="btn btn-dark rounded-pill px-4 py-2 fw-semibold shadow-sm">
                <i class="bi bi-box-arrow-left me-2"></i> Voltar para o Login
            </button>
        </div>
    <?php endif; ?>
</div>

<!-- Modal de Ações do Quarto -->
<div class="modal fade" id="menuSuspensoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <div>
                    <h5 class="modal-title fw-bold mb-0">Suíte <span id="quartoModalNumero"></span></h5>
                    <small class="text-white-50" id="quartoModalSub"></small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body p-3 bg-light">
                <div id="opcoesContainer" class="d-grid gap-2"></div>
            </div>
            <div class="modal-footer bg-white border-top-0 pt-0">
                <button type="button" class="btn btn-outline-secondary w-100 rounded-3 fw-semibold" data-bs-dismiss="modal">Cancelar</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Detalhes da Última Locação -->
<div class="modal fade" id="detalhesQuartoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <h5 class="modal-title fw-bold" id="detalhesQuartoModalLabel">Detalhes do Quarto</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body" id="detalhesQuartoBody"></div>
            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<!-- Toast Zone -->
<div class="position-fixed top-0 start-50 translate-middle-x p-3" style="z-index: 1080;" id="toastZone"></div>

<?php include 'menu.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const CARGO = <?= json_encode($cargo) ?>;
let dadosQuartos = <?= json_encode($initialData, JSON_UNESCAPED_UNICODE) ?>;
let filtroAtual = <?= json_encode($filtroInicial) ?>;
let modalAcoes = null, modalDetalhes = null;

const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

function formatarTempoDecorrido(ts, agoraTs) {
    if (!ts) return '';
    const diffMin = Math.max(0, Math.floor((agoraTs - ts) / 60));
    if (diffMin < 1) return 'agora mesmo';
    if (diffMin < 60) return `há ${diffMin}m`;
    const h = Math.floor(diffMin / 60);
    const m = diffMin % 60;
    if (h < 24) return `há ${h}h ${String(m).padStart(2, '0')}m`;
    const d = Math.floor(h / 24);
    return `há ${d}d ${h % 24}h`;
}

function labelStatus(grupo) {
    switch (grupo) {
        case 'livre': return 'Livre';
        case 'ocupado': return 'Ocupado';
        case 'pernoite': return 'Pernoite';
        case 'limpeza': return 'Limpeza';
        case 'manutencao': return 'Manutenção';
        case 'reservado': return 'Reservado';
        default: return 'Ocupado';
    }
}

function iconeStatus(grupo) {
    switch (grupo) {
        case 'livre': return 'bi-door-open-fill';
        case 'ocupado':
        case 'pernoite': return 'bi-moon-stars-fill';
        case 'limpeza': return 'bi-stars';
        case 'manutencao': return 'bi-tools';
        case 'reservado': return 'bi-bookmark-check-fill';
        default: return 'bi-door-closed-fill';
    }
}

function mostrarToast(msg, tipo = 'dark') {
    const zone = document.getElementById('toastZone');
    const el = document.createElement('div');
    el.className = `alert alert-${tipo} shadow-lg border-0 rounded-pill px-4 py-2 small fw-semibold mb-2`;
    el.innerHTML = `<i class="bi bi-check-circle-fill me-2 text-success"></i>${msg}`;
    zone.appendChild(el);
    setTimeout(() => el.remove(), 3400);
}

function renderizarQuartos() {
    const lista = dadosQuartos.quartos || [];
    const agoraTs = dadosQuartos.agora_ts || Math.floor(Date.now() / 1000);
    document.getElementById('lblAtualizado').textContent = dadosQuartos.atualizado_em || '--';

    // Contadores nos chips
    const cnt = { todos: lista.length, ocupado: 0, livre: 0, limpeza: 0, reservado: 0, manutencao: 0 };
    lista.forEach(q => {
        if (q.grupo === 'ocupado' || q.grupo === 'pernoite') cnt.ocupado++;
        else if (cnt[q.grupo] !== undefined) cnt[q.grupo]++;
    });
    document.getElementById('cntTodos').textContent = cnt.todos;
    document.getElementById('cntOcupado').textContent = cnt.ocupado;
    document.getElementById('cntLivre').textContent = cnt.livre;
    document.getElementById('cntLimpeza').textContent = cnt.limpeza;
    document.getElementById('cntReservado').textContent = cnt.reservado;
    document.getElementById('cntManutencao').textContent = cnt.manutencao;

    document.querySelectorAll('#filtroChips .status-chip').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.filtro === filtroAtual);
    });

    const filtrados = lista.filter(q => {
        if (filtroAtual === 'todos') return true;
        if (filtroAtual === 'ocupado') return q.grupo === 'ocupado' || q.grupo === 'pernoite';
        return q.grupo === filtroAtual;
    });

    document.getElementById('lblMostrando').textContent = `Exibindo ${filtrados.length} de ${lista.length} suítes`;

    const grid = document.getElementById('gridQuartos');
    if (!filtrados.length) {
        grid.innerHTML = `<div class="col-12"><div class="alert alert-light border text-center py-4 text-muted mb-0">Nenhum quarto com o status selecionado.</div></div>`;
        return;
    }

    const LIMITE_LIMPEZA_MIN = 25;
    const atrasadasLimpeza = lista
        .filter(q => q.grupo === 'limpeza' && q.ts > 0 && Math.floor((agoraTs - q.ts) / 60) >= LIMITE_LIMPEZA_MIN)
        .map(q => ({ num: q.num, min: Math.floor((agoraTs - q.ts) / 60) }));

    const bannerLimpeza = document.getElementById('alertaLimpezaBanner');
    if (atrasadasLimpeza.length > 0) {
        const resumoStr = atrasadasLimpeza.map(x => `Suíte ${x.num} (${x.min} min)`).join(', ');
        document.getElementById('alertaLimpezaTexto').textContent =
            `${atrasadasLimpeza.length} suíte(s) em limpeza há mais de ${LIMITE_LIMPEZA_MIN} min: ${resumoStr}`;
        bannerLimpeza.classList.remove('d-none');
    } else {
        bannerLimpeza.classList.add('d-none');
    }

    grid.innerHTML = filtrados.map(q => {
        const tempo = formatarTempoDecorrido(q.ts, agoraTs);
        const minDecorridos = q.ts > 0 ? Math.max(0, Math.floor((agoraTs - q.ts) / 60)) : 0;
        const limpezaAtrasada = (q.grupo === 'limpeza' && minDecorridos >= LIMITE_LIMPEZA_MIN);
        const badgeAtrasoHtml = limpezaAtrasada
            ? `<div class="badge-limpeza-atraso"><i class="bi bi-exclamation-triangle-fill"></i>Atrasada ${minDecorridos}m</div>`
            : '';
        const clickCard = (CARGO !== 'comum') ? `onclick="carregarDadosQuarto(${q.num})"` : `onclick="abrirMenuAcoes(${q.num})"`;
        return `
            <div class="col">
                <div class="suite-card ${q.grupo} ${limpezaAtrasada ? 'limpeza-atrasada' : ''}" ${clickCard}>
                    <div class="suite-head">
                        <span class="suite-num">${q.num}</span>
                        <span class="suite-tipo" title="${escHtml(q.tipo)}">${escHtml(q.tipo)}</span>
                    </div>
                    <div class="suite-body">
                        <div class="suite-status-lbl">
                            <i class="bi ${iconeStatus(q.grupo)}" style="font-size:0.82rem;"></i>
                            <span>${labelStatus(q.grupo)}</span>
                        </div>
                        <div class="suite-tempo">${tempo ? `${tempo} • ${escHtml(q.hora)}` : escHtml(q.hora)}</div>
                        ${badgeAtrasoHtml}
                    </div>
                    <div class="suite-foot">
                        <button type="button" class="btn-suite-acao" onclick="event.stopPropagation(); abrirMenuAcoes(${q.num});">
                            <i class="bi bi-sliders2"></i> Ações
                        </button>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

async function atualizarQuartos(manual = false) {
    const btn = document.getElementById('btnAtualizar');
    if (manual && btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    }
    try {
        dadosQuartos = await fetch('quartos.php?ajax=1', { credentials: 'same-origin' }).then(r => r.json());
        renderizarQuartos();
    } catch (e) {
        if (manual) mostrarToast('Erro ao atualizar quartos.', 'danger');
    } finally {
        if (manual && btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i>';
        }
    }
}

async function enviarComando(acao, destino, descricaoToast) {
    const comando = encodeURIComponent(acao + ' ' + destino);
    mostrarToast(descricaoToast);
    try {
        await fetch('requisicao.php?dados=' + comando, { credentials: 'same-origin' });
        // Reconsulta automaticamente após o Java processar o MQTT
        setTimeout(() => atualizarQuartos(false), 1500);
        setTimeout(() => atualizarQuartos(false), 3500);
    } catch (e) {
        mostrarToast('Erro ao enviar comando para o servidor.', 'danger');
    }
}

function acionarPortao(lado) {
    const label = lado === 'entrada' ? 'Portão de Entrada acionado!' : 'Portão de Saída acionado!';
    enviarComando('abrir', lado, label);
}

function abrirMenuAcoes(numQuarto) {
    const q = (dadosQuartos.quartos || []).find(item => item.num === numQuarto);
    if (!q) return;

    document.getElementById('quartoModalNumero').textContent = q.num;
    document.getElementById('quartoModalSub').textContent = `${q.tipo} • Status atual: ${labelStatus(q.grupo)}`;

    const container = document.getElementById('opcoesContainer');
    container.innerHTML = '';

    // Aviso proeminente quando a suíte está reservada ou possui reserva agendada
    if (q.status === 'reservado' || q.reserva) {
        const boxWarn = document.createElement('div');
        boxWarn.className = 'alert alert-warning border-warning-subtle rounded-3 p-2 small mb-2 text-start';
        const det = q.reserva
            ? `${escHtml(q.reserva.data)} às ${escHtml(q.reserva.hora)}${q.reserva.valor_pago ? ' • Pago: R$ ' + escHtml(q.reserva.valor_pago) : ''}${q.reserva.obs ? '<br>' + escHtml(q.reserva.obs) : ''}`
            : 'Este quarto está marcado como RESERVADO.';
        boxWarn.innerHTML = `<div class="fw-bold text-danger mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Suíte com Reserva Ativa!</div><div>${det}</div>`;
        container.appendChild(boxWarn);
    }

    function addBtn(texto, icone, acao, btnClass) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = `btn modal-action-btn ${btnClass}`;
        b.innerHTML = `<i class="bi ${icone}"></i> ${texto}`;
        b.onclick = () => {
            if ((acao === 'disponibilizar' || acao === 'manutencao') && (q.status === 'reservado' || q.reserva)) {
                const resumoRes = q.reserva
                    ? `\nReserva: ${q.reserva.data} às ${q.reserva.hora}` + (q.reserva.obs ? `\nObs: ${q.reserva.obs}` : '')
                    : '';
                if (!confirm(`ATENÇÃO: A Suíte ${q.num} possui uma RESERVA ativa!${resumoRes}\n\nTem certeza que deseja continuar e executar "${texto}"?`)) {
                    return;
                }
            }
            if (modalAcoes) modalAcoes.hide();
            enviarComando(acao, q.num, `"${texto}" enviado para a Suíte ${q.num}!`);
        };
        container.appendChild(b);
    }

    // Sempre permite abrir/fechar o portão da suíte
    addBtn('Abrir / Fechar Portão', 'bi-door-open-fill', 'abrir', 'btn-dark');

    switch (q.status) {
        case 'limpeza':
            addBtn('Disponibilizar Quarto', 'bi-check-circle-fill', 'disponibilizar', 'btn-success');
            addBtn('Iniciar Manutenção', 'bi-tools', 'manutencao', 'btn-secondary');
            addBtn('Reservar Quarto', 'bi-bookmark-check-fill', 'reservar', 'btn-primary');
            break;
        case 'manutencao':
            addBtn('Disponibilizar Quarto', 'bi-check-circle-fill', 'disponibilizar', 'btn-success');
            break;
        case 'livre':
            addBtn('Iniciar Locação', 'bi-play-circle-fill', 'locar', 'btn-success');
            addBtn('Reservar Quarto', 'bi-bookmark-check-fill', 'reservar', 'btn-primary');
            addBtn('Iniciar Manutenção', 'bi-tools', 'manutencao', 'btn-secondary');
            break;
        case 'reservado':
            addBtn('Disponibilizar Quarto', 'bi-check-circle-fill', 'disponibilizar', 'btn-success');
            break;
        default: // ocupado / ocupado-pernoite
            const aCheckout = document.createElement('a');
            aCheckout.className = 'btn modal-action-btn btn-danger mt-1';
            aCheckout.href = 'checkout.php?quarto=' + encodeURIComponent(q.num);
            aCheckout.innerHTML = '<i class="bi bi-cash-stack"></i> Encerrar Locação (Checkout)';
            container.appendChild(aCheckout);
            break;
    }

    if (!modalAcoes) modalAcoes = new bootstrap.Modal(document.getElementById('menuSuspensoModal'));
    modalAcoes.show();
}

function carregarDadosQuarto(numeroQuarto) {
    if (!modalDetalhes) modalDetalhes = new bootstrap.Modal(document.getElementById('detalhesQuartoModal'));
    const body = document.getElementById('detalhesQuartoBody');
    document.getElementById('detalhesQuartoModalLabel').textContent = `Detalhes da Suíte ${numeroQuarto}`;
    body.innerHTML = '<div class="text-center p-5 text-muted"><div class="spinner-border text-primary mb-2"></div><div>Carregando dados da suíte...</div></div>';
    modalDetalhes.show();

    fetch('obter_dados_quarto.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'numeroquarto=' + encodeURIComponent(numeroQuarto),
        credentials: 'same-origin'
    })
    .then(r => r.text())
    .then(html => { body.innerHTML = html; })
    .catch(() => { body.innerHTML = '<div class="alert alert-danger text-center">Erro ao carregar dados do quarto.</div>'; });
}

// Listeners de filtro
document.querySelectorAll('#filtroChips .status-chip').forEach(btn => {
    btn.addEventListener('click', () => {
        filtroAtual = btn.dataset.filtro;
        renderizarQuartos();
    });
});

// Init + auto-refresh silencioso a cada 15s
renderizarQuartos();
setInterval(() => {
    if (!document.hidden) atualizarQuartos(false);
}, 15000);
</script>
</body>
</html>
