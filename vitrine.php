<?php
date_default_timezone_set('America/Sao_Paulo');

$filial = isset($_GET['filial']) ? strtolower(trim($_GET['filial'])) : (isset($_POST['filial']) ? strtolower(trim($_POST['filial'])) : '');
if (!$filial && isset($_COOKIE['usuario_filial'])) {
    $filial = strtolower(trim($_COOKIE['usuario_filial']));
}

$nomesPadrao = [
    'toledo' => 'Motel Toledo',
    'abelardo' => 'Motel Abelardo',
    'xanxere' => 'Motel Xanxerê',
    'venus' => 'Motel Vênus'
];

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
        http_response_code(400);
        die("Unidade não informada. Use ?filial=toledo, abelardo, xanxere ou venus.");
}

include_once 'mqtt_helper.php';

$conexao = conectarAoBanco();
if (!$conexao || $conexao->connect_error) {
    http_response_code(500);
    die("Não foi possível carregar a vitrine no momento.");
}

// Garante tabelas da Vitrine (idempotente)
@$conexao->query("
    CREATE TABLE IF NOT EXISTS vitrine_config (
        id INT NOT NULL PRIMARY KEY DEFAULT 1,
        nome_exibicao VARCHAR(120) DEFAULT NULL,
        slogan VARCHAR(220) DEFAULT 'Conforto, discrição e privacidade 24 horas',
        whatsapp VARCHAR(30) DEFAULT '',
        endereco VARCHAR(255) DEFAULT '',
        maps_url VARCHAR(400) DEFAULT '',
        capa_url VARCHAR(400) DEFAULT '',
        cor_destaque VARCHAR(20) DEFAULT '#e11d48',
        tempo_reserva_min INT DEFAULT 30,
        reservas_ativas TINYINT(1) DEFAULT 1,
        atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB
");

@$conexao->query("
    CREATE TABLE IF NOT EXISTS vitrine_categorias (
        tipoquarto VARCHAR(80) NOT NULL PRIMARY KEY,
        titulo_exibicao VARCHAR(120) DEFAULT NULL,
        descricao TEXT DEFAULT NULL,
        comodidades TEXT DEFAULT NULL,
        fotos_json TEXT DEFAULT NULL,
        ordem INT DEFAULT 0,
        visivel TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB
");

@$conexao->query("
    CREATE TABLE IF NOT EXISTS vitrine_reservas (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(20) NOT NULL,
        tipoquarto VARCHAR(80) NOT NULL,
        numero_quarto INT NOT NULL,
        periodo VARCHAR(80) DEFAULT NULL,
        valor_estimado DECIMAL(10,2) DEFAULT 0.00,
        cliente_nome VARCHAR(100) DEFAULT NULL,
        cliente_telefone VARCHAR(30) DEFAULT NULL,
        criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        expira_em DATETIME NOT NULL,
        status VARCHAR(20) DEFAULT 'ativa',
        INDEX idx_vres_codigo (codigo),
        INDEX idx_vres_data (criado_em)
    ) ENGINE=InnoDB
");

function carregarConfigVitrine($conexao, $filial, $nomesPadrao) {
    $cfg = [
        'nome_exibicao' => $nomesPadrao[$filial] ?? ('Motel ' . ucfirst($filial)),
        'slogan' => 'Conforto, discrição e privacidade 24 horas',
        'whatsapp' => '',
        'endereco' => '',
        'maps_url' => '',
        'capa_url' => '',
        'cor_destaque' => '#e11d48',
        'tempo_reserva_min' => 30,
        'reservas_ativas' => 1
    ];
    $res = @$conexao->query("SELECT * FROM vitrine_config WHERE id = 1 LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        foreach ($cfg as $k => $v) {
            if (isset($row[$k]) && $row[$k] !== null && $row[$k] !== '') {
                $cfg[$k] = $row[$k];
            }
        }
        $cfg['reservas_ativas'] = (int)$row['reservas_ativas'];
        $cfg['tempo_reserva_min'] = max(10, (int)$row['tempo_reserva_min']);
    }
    return $cfg;
}

function carregarCategoriasVitrine($conexao) {
    // Metadados cadastrados na vitrine
    $metaMap = [];
    $resMeta = @$conexao->query("SELECT * FROM vitrine_categorias");
    if ($resMeta) {
        while ($m = $resMeta->fetch_assoc()) {
            $metaMap[strtolower(trim($m['tipoquarto']))] = $m;
        }
    }

    // Períodos por quarto (se existir tabela periodos_quarto)
    $periodosPorQuarto = [];
    $chkPer = @$conexao->query("SHOW TABLES LIKE 'periodos_quarto'");
    if ($chkPer && $chkPer->num_rows > 0) {
        $resPer = @$conexao->query("SELECT numeroquarto, descricao, tempo_minutos, valor, is_pernoite, ordem FROM periodos_quarto ORDER BY numeroquarto, ordem ASC");
        if ($resPer) {
            while ($p = $resPer->fetch_assoc()) {
                $nq = (int)$p['numeroquarto'];
                $periodosPorQuarto[$nq][] = [
                    'descricao' => $p['descricao'],
                    'tempo_minutos' => (int)$p['tempo_minutos'],
                    'valor' => round((float)$p['valor'], 2),
                    'is_pernoite' => (bool)$p['is_pernoite']
                ];
            }
        }
    }

    // Quartos + status ao vivo
    $sql = "
        SELECT q.numeroquarto, COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto,
               q.valorquarto, q.pernoitequarto, s.atualquarto
        FROM quartos q
        LEFT JOIN status s ON s.numeroquarto = q.numeroquarto
        ORDER BY q.valorquarto ASC, q.numeroquarto ASC
    ";
    $grupos = [];
    $resQ = $conexao->query($sql);
    if ($resQ) {
        while ($r = $resQ->fetch_assoc()) {
            $tipo = trim($r['tipoquarto']);
            $key = strtolower($tipo);
            $meta = $metaMap[$key] ?? null;
            if ($meta && isset($meta['visivel']) && (int)$meta['visivel'] === 0) {
                continue;
            }
            $nq = (int)$r['numeroquarto'];
            if (!isset($grupos[$key])) {
                $fotos = [];
                if ($meta && !empty($meta['fotos_json'])) {
                    $dec = json_decode($meta['fotos_json'], true);
                    if (is_array($dec)) $fotos = array_values(array_filter($dec));
                }
                $comodidades = [];
                if ($meta && !empty($meta['comodidades'])) {
                    $comodidades = array_values(array_filter(array_map('trim', explode(',', $meta['comodidades']))));
                }
                if (empty($comodidades)) {
                    $comodidades = ['Garagem Privativa', 'Ar-Condicionado', 'Wi-Fi Grátis', 'TV'];
                    if (stripos($tipo, 'hidro') !== false || stripos($tipo, 'master') !== false) {
                        array_unshift($comodidades, 'Hidromassagem');
                    }
                }
                $periodos = $periodosPorQuarto[$nq] ?? [
                    ['descricao' => 'Período', 'tempo_minutos' => 120, 'valor' => round((float)$r['valorquarto'], 2), 'is_pernoite' => false],
                    ['descricao' => 'Pernoite', 'tempo_minutos' => 720, 'valor' => round((float)$r['pernoitequarto'], 2), 'is_pernoite' => true]
                ];
                $grupos[$key] = [
                    'tipoquarto' => $tipo,
                    'titulo' => ($meta && !empty($meta['titulo_exibicao'])) ? $meta['titulo_exibicao'] : ('Suíte ' . ucfirst($tipo)),
                    'descricao' => ($meta && !empty($meta['descricao'])) ? $meta['descricao'] : 'Ambiente climatizado, discreto e preparado para momentos especiais com total privacidade.',
                    'comodidades' => $comodidades,
                    'fotos' => $fotos,
                    'ordem' => $meta ? (int)$meta['ordem'] : 99,
                    'periodos' => $periodos,
                    'menor_valor' => min(array_map(fn($x) => $x['valor'], $periodos)),
                    'total_suites' => 0,
                    'livres_agora' => 0
                ];
            }
            $grupos[$key]['total_suites']++;
            if (strtolower(trim((string)$r['atualquarto'])) === 'livre') {
                $grupos[$key]['livres_agora']++;
            }
        }
    }

    $lista = array_values($grupos);
    usort($lista, function ($a, $b) {
        if ($a['ordem'] !== $b['ordem']) return $a['ordem'] <=> $b['ordem'];
        return $a['menor_valor'] <=> $b['menor_valor'];
    });
    return $lista;
}

// Endpoint de Reserva Rápida Online (POST JSON)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'reservar') {
    header('Content-Type: application/json; charset=utf-8');
    $cfg = carregarConfigVitrine($conexao, $filial, $nomesPadrao);
    if (empty($cfg['reservas_ativas'])) {
        echo json_encode(['ok' => false, 'erro' => 'Reservas online estão temporariamente pausadas nesta unidade.']);
        $conexao->close();
        exit;
    }

    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $tipo = trim((string)($body['tipoquarto'] ?? ''));
    $periodo = trim((string)($body['periodo'] ?? 'Período'));
    $valorEst = (float)($body['valor'] ?? 0);
    $nome = substr(trim((string)($body['nome'] ?? '')), 0, 80);
    $tel = substr(trim((string)($body['telefone'] ?? '')), 0, 25);

    if ($tipo === '' || $tel === '') {
        echo json_encode(['ok' => false, 'erro' => 'Informe seu WhatsApp/telefone para confirmar a reserva.']);
        $conexao->close();
        exit;
    }

    // Seleciona uma suíte livre nesta categoria (que não tenha locação aberta!)
    $stmt = $conexao->prepare("
        SELECT q.numeroquarto
        FROM quartos q
        JOIN status s ON s.numeroquarto = q.numeroquarto
        LEFT JOIN registralocado r ON r.numquarto = q.numeroquarto AND r.horafim IS NULL
        WHERE LOWER(TRIM(q.tipoquarto)) = LOWER(TRIM(?))
          AND s.atualquarto = 'livre'
          AND r.idlocacao IS NULL
        ORDER BY q.numeroquarto ASC
        LIMIT 1
    ");
    $stmt->bind_param("s", $tipo);
    $stmt->execute();
    $resFree = $stmt->get_result();
    $rowFree = $resFree ? $resFree->fetch_assoc() : null;
    $stmt->close();

    if (!$rowFree) {
        echo json_encode(['ok' => false, 'erro' => 'Ops! A última suíte desta categoria acabou de ser ocupada. Escolha outra categoria disponível.']);
        $conexao->close();
        exit;
    }

    $numQuarto = (int)$rowFree['numeroquarto'];
    $codigo = 'RES-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
    $tempoMin = (int)$cfg['tempo_reserva_min'];
    $expiraEm = date('Y-m-d H:i:s', time() + ($tempoMin * 60));
    $expiraHora = date('H:i', time() + ($tempoMin * 60));

    // 1. Grava em vitrine_reservas
    $stmtIns = $conexao->prepare("
        INSERT INTO vitrine_reservas (codigo, tipoquarto, numero_quarto, periodo, valor_estimado, cliente_nome, cliente_telefone, expira_em, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ativa')
    ");
    $stmtIns->bind_param("ssisdsss", $codigo, $tipo, $numQuarto, $periodo, $valorEst, $nome, $tel, $expiraEm);
    $stmtIns->execute();
    $stmtIns->close();

    // 2. Grava também na tabela `reservas` do ERP para aparecer na barra de reservas da TelaPrincipal
    $obsReserva = "ONLINE {$codigo}" . ($nome ? " - {$nome}" : "") . " ({$tel}) • {$periodo}";
    $hojeData = date('Y-m-d');
    $agoraHora = date('H:i:s');
    $permTipo = (stripos($periodo, 'pernoite') !== false) ? 'pernoite' : 'periodo';
    $stmtErp = @$conexao->prepare("INSERT INTO reservas (numero_quarto, data_entrada, horario_entrada, tempo_permanencia, valor_pago, observacao) VALUES (?, ?, ?, ?, '0.00', ?)");
    if ($stmtErp) {
        $numStr = (string)$numQuarto;
        $stmtErp->bind_param("sssss", $numStr, $hojeData, $agoraHora, $permTipo, $obsReserva);
        @$stmtErp->execute();
        $stmtErp->close();
    }

    // 3. Marca o quarto como reservado no banco e avisa o Java imediatamente via MQTT!
    $stmtSt = $conexao->prepare("UPDATE status SET atualquarto = 'reservado', horastatus = NOW() WHERE numeroquarto = ? AND atualquarto = 'livre'");
    $stmtSt->bind_param("i", $numQuarto);
    $stmtSt->execute();
    $stmtSt->close();

    @publicarComandoMqtt($filial, json_encode(['id' => -1, 'comando' => "reservar {$numQuarto}"]));

    echo json_encode([
        'ok' => true,
        'reserva' => [
            'codigo' => $codigo,
            'tipoquarto' => $tipo,
            'periodo' => $periodo,
            'valor' => $valorEst,
            'expira_min' => $tempoMin,
            'expira_hora' => $expiraHora
        ]
    ], JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

// Endpoint AJAX para atualizar disponibilidade ao vivo
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'categorias' => carregarCategoriasVitrine($conexao),
        'atualizado_em' => date('H:i')
    ], JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

$cfg = carregarConfigVitrine($conexao, $filial, $nomesPadrao);
$categorias = carregarCategoriasVitrine($conexao);
$conexao->close();

$corDestaque = preg_match('/^#[0-9a-fA-F]{6}$/', $cfg['cor_destaque']) ? $cfg['cor_destaque'] : '#e11d48';
$whatsLimpo = preg_replace('/\D+/', '', (string)$cfg['whatsapp']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($cfg['nome_exibicao']) ?> • Suítes e Reserva Online</title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --accent: <?= $corDestaque ?>;
            --bg-dark: #090d16;
            --card-dark: #111827;
            --card-border: rgba(255, 255, 255, 0.09);
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-dark);
            color: #f8fafc;
            min-height: 100vh;
            padding-bottom: 48px !important;
        }
        .hero-vitrine {
            position: relative;
            background: radial-gradient(circle at top right, rgba(225, 29, 72, 0.28), transparent 55%),
                        linear-gradient(160deg, #0f172a 0%, #090d16 100%);
            border-bottom: 1px solid var(--card-border);
            padding: 36px 0 28px;
            overflow: hidden;
        }
        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 5px 13px;
            border-radius: 999px;
            background: rgba(16, 185, 129, 0.14);
            border: 1px solid rgba(16, 185, 129, 0.35);
            color: #34d399;
            font-size: 0.76rem;
            font-weight: 700;
        }
        .pulse-live {
            width: 8px; height: 8px; border-radius: 50%; background: #10b981;
            box-shadow: 0 0 0 0 rgba(16,185,129,0.7);
            animation: pulseG 2s infinite;
        }
        @keyframes pulseG {
            0% { box-shadow: 0 0 0 0 rgba(16,185,129,0.7); }
            70% { box-shadow: 0 0 0 8px rgba(16,185,129,0); }
            100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); }
        }
        .suite-showcase {
            background: var(--card-dark);
            border: 1px solid var(--card-border);
            border-radius: 20px;
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
            transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .suite-showcase:hover {
            transform: translateY(-4px);
            border-color: rgba(255, 255, 255, 0.22);
        }
        .suite-cover {
            position: relative;
            height: 210px;
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            overflow: hidden;
        }
        .suite-cover img {
            width: 100%; height: 100%; object-fit: cover;
        }
        .suite-cover-placeholder {
            width: 100%; height: 100%;
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            background: radial-gradient(circle at center, rgba(225,29,72,0.22), rgba(15,23,42,0.95));
            color: rgba(255,255,255,0.65);
        }
        .avail-badge {
            position: absolute; top: 12px; left: 12px;
            padding: 5px 11px; border-radius: 999px;
            font-size: 0.74rem; font-weight: 800;
            backdrop-filter: blur(8px);
        }
        .avail-yes { background: rgba(5, 150, 105, 0.9); color: #fff; }
        .avail-no { background: rgba(71, 85, 105, 0.88); color: #e2e8f0; }
        .price-pill-top {
            position: absolute; bottom: 12px; right: 12px;
            padding: 6px 12px; border-radius: 12px;
            background: rgba(9, 13, 22, 0.86);
            border: 1px solid rgba(255, 255, 255, 0.14);
            backdrop-filter: blur(8px);
            font-weight: 800; font-size: 0.92rem; color: #fff;
        }
        .amenity-chip {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 4px 10px; border-radius: 999px;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.09);
            color: #cbd5e1; font-size: 0.73rem; font-weight: 600;
        }
        .period-row {
            display: flex; justify-content: space-between; align-items: center;
            padding: 8px 12px; border-radius: 10px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.06);
            font-size: 0.86rem;
        }
        .btn-accent {
            background: var(--accent);
            border: none;
            color: #fff;
            font-weight: 700;
            border-radius: 12px;
            padding: 11px 16px;
            transition: filter 0.15s ease, transform 0.15s ease;
        }
        .btn-accent:hover { filter: brightness(1.1); color: #fff; transform: translateY(-1px); }
        .modal-dark { background: #111827; color: #f8fafc; border: 1px solid rgba(255,255,255,0.12); border-radius: 20px; }
        .form-control-dark, .form-select-dark {
            background: #0f172a; border: 1px solid rgba(255,255,255,0.14); color: #f8fafc; border-radius: 11px;
        }
        .form-control-dark:focus, .form-select-dark:focus {
            background: #0f172a; color: #fff; border-color: var(--accent); box-shadow: none;
        }
    </style>
</head>
<body>

<!-- Hero -->
<header class="hero-vitrine mb-4">
    <div class="container" style="max-width: 1120px;">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="hero-badge mb-2">
                    <span class="pulse-live"></span>
                    Disponibilidade ao vivo • Sem taxa de intermediação
                </div>
                <h1 class="fw-extrabold mb-1" style="font-size: clamp(1.7rem, 4vw, 2.4rem); letter-spacing: -0.5px;">
                    <?= htmlspecialchars($cfg['nome_exibicao']) ?>
                </h1>
                <p class="text-white-50 mb-0"><?= htmlspecialchars($cfg['slogan']) ?></p>
                <?php if (!empty($cfg['endereco'])): ?>
                    <div class="small text-white-50 mt-2">
                        <i class="bi bi-geo-alt-fill text-danger me-1"></i><?= htmlspecialchars($cfg['endereco']) ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if (!empty($whatsLimpo)): ?>
                    <a href="https://wa.me/55<?= $whatsLimpo ?>" target="_blank" class="btn btn-success rounded-pill px-4 fw-semibold">
                        <i class="bi bi-whatsapp me-1"></i> WhatsApp
                    </a>
                <?php endif; ?>
                <?php if (!empty($cfg['maps_url'])): ?>
                    <a href="<?= htmlspecialchars($cfg['maps_url']) ?>" target="_blank" class="btn btn-outline-light rounded-pill px-4 fw-semibold">
                        <i class="bi bi-map me-1"></i> Como Chegar
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</header>

<!-- Catálogo de Suítes -->
<main class="container" style="max-width: 1120px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="fw-bold mb-0">Nossas Suítes</h5>
            <div class="small text-white-50">Escolha sua categoria favorita e garanta agora com retenção de <?= (int)$cfg['tempo_reserva_min'] ?> minutos</div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" onclick="atualizarDisponibilidade()">
            <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
        </button>
    </div>

    <div class="row g-4" id="gridSuites"></div>

    <footer class="text-center text-white-50 small mt-5 pt-4 border-top" style="border-color: rgba(255,255,255,0.08) !important;">
        <div><strong><?= htmlspecialchars($cfg['nome_exibicao']) ?></strong> • Reserva direta, rápida e discreta</div>
        <div class="mt-1 opacity-75">Tecnologia Motel Inteligente</div>
    </footer>
</main>

<!-- Modal Reserva Rápida -->
<div class="modal fade" id="modalReserva" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content modal-dark p-2">
            <div class="modal-header border-0 pb-1">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="resTitulo">Reservar Suíte</h5>
                    <div class="small text-white-50">Retenção garantida por <?= (int)$cfg['tempo_reserva_min'] ?> minutos • Pagamento no motel</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="resFormWrap">
                <form id="formReserva" class="d-grid gap-3">
                    <input type="hidden" id="resTipo">
                    <div>
                        <label class="form-label small text-white-50 fw-semibold">Escolha o Período</label>
                        <select id="resPeriodo" class="form-select form-select-dark"></select>
                    </div>
                    <div>
                        <label class="form-label small text-white-50 fw-semibold">Seu WhatsApp / Telefone *</label>
                        <input type="tel" id="resTelefone" class="form-control form-control-dark" placeholder="(00) 99999-9999" required>
                    </div>
                    <div>
                        <label class="form-label small text-white-50 fw-semibold">Nome ou Apelido (opcional, total discrição)</label>
                        <input type="text" id="resNome" class="form-control form-control-dark" placeholder="Ex: João / Casal">
                    </div>
                    <div id="resErro" class="alert alert-danger py-2 small d-none mb-0"></div>
                    <button type="submit" id="btnConfirmarRes" class="btn btn-accent w-100 py-2">
                        <i class="bi bi-check2-circle me-1"></i> Confirmar Reserva Agora
                    </button>
                </form>
            </div>
            <div class="modal-body d-none text-center py-4" id="resSucessoWrap">
                <div class="mb-2"><i class="bi bi-check-circle-fill text-success" style="font-size:3rem;"></i></div>
                <h4 class="fw-bold mb-1">Suíte Reservada!</h4>
                <div class="small text-white-50 mb-3">Informe o código abaixo ao chegar na portaria:</div>
                <div class="py-3 px-4 rounded-4 d-inline-block mb-3" style="background:rgba(16,185,129,0.14);border:1px dashed #34d399;">
                    <div class="fs-2 fw-bold text-success font-monospace" id="sucCodigo">RES-0000</div>
                </div>
                <div class="small text-white-50 mb-3" id="sucDetalhes"></div>
                <div class="d-grid gap-2">
                    <?php if (!empty($whatsLimpo)): ?>
                        <a id="btnWhatsReserva" href="#" target="_blank" class="btn btn-success rounded-pill fw-semibold">
                            <i class="bi bi-whatsapp me-1"></i> Enviar Comprovante no WhatsApp
                        </a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-outline-light rounded-pill" data-bs-dismiss="modal">Fechar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="application/json" id="vitrine-data"><?= json_encode([
    'filial' => $filial,
    'reservas_ativas' => (bool)$cfg['reservas_ativas'],
    'whatsapp' => $whatsLimpo,
    'categorias' => $categorias
], JSON_UNESCAPED_UNICODE) ?></script>
<script>
const V = JSON.parse(document.getElementById('vitrine-data').textContent);
let categorias = V.categorias || [];
const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));

function renderizarSuites() {
    const grid = document.getElementById('gridSuites');
    if (!categorias.length) {
        grid.innerHTML = `<div class="col-12"><div class="text-center text-white-50 py-5">Nenhuma categoria de suíte disponível no momento.</div></div>`;
        return;
    }

    grid.innerHTML = categorias.map((c, idx) => {
        const disponivel = c.livres_agora > 0;
        const coverHtml = (c.fotos && c.fotos.length > 0)
            ? `<img src="${esc(c.fotos[0])}" alt="${esc(c.titulo)}" loading="lazy">`
            : `<div class="suite-cover-placeholder"><i class="bi bi-stars fs-1 mb-1"></i><span class="small fw-semibold">${esc(c.titulo)}</span></div>`;

        const availHtml = disponivel
            ? `<span class="avail-badge avail-yes"><i class="bi bi-check-circle-fill me-1"></i>${c.livres_agora} livre(s) agora</span>`
            : `<span class="avail-badge avail-no"><i class="bi bi-clock me-1"></i>Ocupadas no momento</span>`;

        const amenHtml = (c.comodidades || []).map(a => `<span class="amenity-chip"><i class="bi bi-check2 text-info"></i>${esc(a)}</span>`).join('');
        const perHtml = (c.periodos || []).map(p => `
            <div class="period-row">
                <span class="text-white-50 fw-medium">${esc(p.descricao)}</span>
                <strong class="text-white">${fmtBRL(p.valor)}</strong>
            </div>`).join('');

        const btnReserva = (V.reservas_ativas && disponivel)
            ? `<button type="button" class="btn btn-accent w-100 mt-3" onclick="abrirReserva(${idx})"><i class="bi bi-lightning-charge-fill me-1"></i>Reservar Agora</button>`
            : `<button type="button" class="btn btn-secondary w-100 mt-3 rounded-3" disabled>${V.reservas_ativas ? 'Aguardando Liberação' : 'Consulte na Portaria'}</button>`;

        return `
            <div class="col-12 col-md-6 col-lg-4">
                <div class="suite-showcase">
                    <div class="suite-cover">
                        ${coverHtml}
                        ${availHtml}
                        <span class="price-pill-top">a partir de ${fmtBRL(c.menor_valor)}</span>
                    </div>
                    <div class="p-3 p-md-4 d-flex flex-column flex-grow-1">
                        <h5 class="fw-bold mb-1">${esc(c.titulo)}</h5>
                        <p class="small text-white-50 mb-3">${esc(c.descricao)}</p>
                        <div class="d-flex flex-wrap gap-1 mb-3">${amenHtml}</div>
                        <div class="d-grid gap-2 mt-auto">${perHtml}</div>
                        ${btnReserva}
                    </div>
                </div>
            </div>`;
    }).join('');
}

let modalRes = null;
function abrirReserva(idx) {
    const c = categorias[idx];
    if (!c) return;
    document.getElementById('resTitulo').textContent = 'Reservar ' + c.titulo;
    document.getElementById('resTipo').value = c.tipoquarto;
    document.getElementById('resErro').classList.add('d-none');
    document.getElementById('resFormWrap').classList.remove('d-none');
    document.getElementById('resSucessoWrap').classList.add('d-none');

    const sel = document.getElementById('resPeriodo');
    sel.innerHTML = (c.periodos || []).map(p =>
        `<option value="${esc(p.descricao)}" data-valor="${p.valor}">${esc(p.descricao)} — ${fmtBRL(p.valor)}</option>`
    ).join('');

    if (!modalRes) modalRes = new bootstrap.Modal(document.getElementById('modalReserva'));
    modalRes.show();
}

document.getElementById('formReserva').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('btnConfirmarRes');
    const erroEl = document.getElementById('resErro');
    erroEl.classList.add('d-none');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Reservando...';

    const sel = document.getElementById('resPeriodo');
    const opt = sel.options[sel.selectedIndex];

    try {
        const resp = await fetch('vitrine.php?filial=' + encodeURIComponent(V.filial) + '&action=reservar', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                tipoquarto: document.getElementById('resTipo').value,
                periodo: sel.value,
                valor: opt ? Number(opt.dataset.valor || 0) : 0,
                nome: document.getElementById('resNome').value,
                telefone: document.getElementById('resTelefone').value
            })
        }).then(r => r.json());

        if (!resp.ok) {
            erroEl.textContent = resp.erro || 'Não foi possível concluir a reserva.';
            erroEl.classList.remove('d-none');
            return;
        }

        const r = resp.reserva;
        document.getElementById('sucCodigo').textContent = r.codigo;
        document.getElementById('sucDetalhes').innerHTML =
            `Categoria <strong>${esc(r.tipoquarto)}</strong> • ${esc(r.periodo)} (${fmtBRL(r.valor)})<br>` +
            `Válida até <strong>${esc(r.expira_hora)}</strong> (${r.expira_min} min).`;

        const btnW = document.getElementById('btnWhatsReserva');
        if (btnW && V.whatsapp) {
            const msg = encodeURIComponent(`Olá! Fiz a reserva online ${r.codigo} para a Suíte ${r.tipoquarto} (${r.periodo}). Estou a caminho!`);
            btnW.href = `https://wa.me/55${V.whatsapp}?text=${msg}`;
        }

        document.getElementById('resFormWrap').classList.add('d-none');
        document.getElementById('resSucessoWrap').classList.remove('d-none');
        atualizarDisponibilidade();
    } catch (err) {
        erroEl.textContent = 'Erro de conexão. Tente novamente.';
        erroEl.classList.remove('d-none');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Confirmar Reserva Agora';
    }
});

async function atualizarDisponibilidade() {
    try {
        const d = await fetch('vitrine.php?filial=' + encodeURIComponent(V.filial) + '&ajax=1').then(r => r.json());
        if (d.categorias) {
            categorias = d.categorias;
            renderizarSuites();
        }
    } catch (_) {}
}

renderizarSuites();
setInterval(() => { if (!document.hidden) atualizarDisponibilidade(); }, 30000);
</script>
</body>
</html>
