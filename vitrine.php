<?php
date_default_timezone_set('America/Sao_Paulo');
require_once __DIR__ . '/vitrine_helper.php';

$filial = isset($_GET['filial']) ? strtolower(trim($_GET['filial'])) : (isset($_POST['filial']) ? strtolower(trim($_POST['filial'])) : '');
if (!$filial && isset($_COOKIE['usuario_filial'])) {
    $filial = strtolower(trim($_COOKIE['usuario_filial']));
}

$conexao = vitrineConectarFilial($filial);
if (!$conexao || $conexao->connect_error) {
    http_response_code(400);
    die("Unidade não informada ou indisponível. Use ?filial=toledo, abelardo, xanxere ou venus.");
}

vitrineGarantirTabelas($conexao);
$cfg = vitrineCarregarConfig($conexao, $filial);

function carregarCategoriasVitrine($conexao, $tsRef = null) {
    if ($tsRef === null) {
        $tsRef = time();
    }
    $tarifasAtivas = vitrineListarTarifasEspeciais($conexao, true);

    $metaMap = [];
    $resMeta = @$conexao->query("SELECT * FROM vitrine_categorias");
    if ($resMeta) {
        while ($m = $resMeta->fetch_assoc()) {
            $metaMap[strtolower(trim($m['tipoquarto']))] = $m;
        }
    }

    $periodosPorQuarto = [];
    $chkPer = @$conexao->query("SHOW TABLES LIKE 'periodos_quarto'");
    if ($chkPer && $chkPer->num_rows > 0) {
        $resPer = @$conexao->query("SELECT numeroquarto, descricao, tempo_minutos, valor, is_pernoite, ordem FROM periodos_quarto ORDER BY numeroquarto, ordem ASC");
        if ($resPer) {
            while ($p = $resPer->fetch_assoc()) {
                $nq = (int)$p['numeroquarto'];
                $periodosPorQuarto[$nq][] = [
                    'descricao' => $p['descricao'],
                    'tempo_minutos' => max(60, (int)$p['tempo_minutos']),
                    'valor' => round((float)$p['valor'], 2),
                    'is_pernoite' => (bool)$p['is_pernoite']
                ];
            }
        }
    }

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
            if ($meta && isset($meta['visivel']) && (int)$meta['visivel'] === 0) continue;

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
                $periodosBase = $periodosPorQuarto[$nq] ?? [
                    ['descricao' => 'Período', 'tempo_minutos' => 120, 'valor' => round((float)$r['valorquarto'], 2), 'is_pernoite' => false],
                    ['descricao' => 'Pernoite', 'tempo_minutos' => 720, 'valor' => round((float)$r['pernoitequarto'], 2), 'is_pernoite' => true]
                ];
                $periodos = [];
                $tarifaAtivaCat = null;
                foreach ($periodosBase as $pb) {
                    $calc = vitrineAplicarTarifaEspecial($tarifasAtivas, (int)$tsRef, $tipo, (string)$pb['descricao'], (float)$pb['valor']);
                    if ($calc['aplicada'] && $tarifaAtivaCat === null) {
                        $tarifaAtivaCat = $calc['tarifa_nome'];
                    }
                    $periodos[] = [
                        'descricao' => $pb['descricao'],
                        'tempo_minutos' => $pb['tempo_minutos'],
                        'valor' => $calc['valor_final'],
                        'valor_base' => $calc['valor_base'],
                        'is_pernoite' => $pb['is_pernoite'],
                        'tarifa_especial' => $calc['aplicada'] ? $calc['tarifa_nome'] : null
                    ];
                }
                $grupos[$key] = [
                    'tipoquarto' => $tipo,
                    'titulo' => ($meta && !empty($meta['titulo_exibicao'])) ? $meta['titulo_exibicao'] : ('Suíte ' . ucfirst($tipo)),
                    'descricao' => ($meta && !empty($meta['descricao'])) ? $meta['descricao'] : 'Ambiente climatizado, discreto e preparado para momentos especiais com total privacidade.',
                    'comodidades' => $comodidades,
                    'fotos' => $fotos,
                    'ordem' => $meta ? (int)$meta['ordem'] : 99,
                    'periodos' => $periodos,
                    'menor_valor' => min(array_map(fn($x) => $x['valor'], $periodos)),
                    'tarifa_ativa' => $tarifaAtivaCat,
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
    usort($lista, fn($a, $b) => ($a['ordem'] !== $b['ordem']) ? ($a['ordem'] <=> $b['ordem']) : ($a['menor_valor'] <=> $b['menor_valor']));
    return $lista;
}

$action = $_GET['action'] ?? '';

// 1. Checagem de disponibilidade ao vivo para qualquer data/horário/período
if ($action === 'checar_disponibilidade') {
    header('Content-Type: application/json; charset=utf-8');
    $tipo = trim((string)($_GET['tipoquarto'] ?? ''));
    $modo = trim((string)($_GET['modo'] ?? 'agora'));
    $data = trim((string)($_GET['data'] ?? date('Y-m-d')));
    $hora = trim((string)($_GET['hora'] ?? date('H:i')));
    $duracao = max(60, (int)($_GET['duracao'] ?? 120));

    $tsIni = ($modo === 'agendar') ? strtotime("$data $hora:00") : time();
    if (!$tsIni || ($modo === 'agendar' && $tsIni < (time() - 300))) {
        echo json_encode(['ok' => true, 'disponivel' => false, 'qtd_disponiveis' => 0, 'motivo' => 'Escolha uma data e horário futuros.']);
        $conexao->close();
        exit;
    }

    $chk = vitrineEncontrarSuiteDisponivel($conexao, $tipo, $tsIni, $duracao);

    // Recalcula preços dos períodos para a data/horário selecionados (tarifas especiais de pico)
    $periodosAtualizados = [];
    $tarifaAtivaData = null;
    foreach (carregarCategoriasVitrine($conexao, $tsIni) as $catD) {
        if (strcasecmp($catD['tipoquarto'], $tipo) === 0) {
            $periodosAtualizados = $catD['periodos'] ?? [];
            $tarifaAtivaData = $catD['tarifa_ativa'] ?? null;
            break;
        }
    }

    echo json_encode([
        'ok' => true,
        'periodos' => $periodosAtualizados,
        'tarifa_especial' => $tarifaAtivaData
    ] + $chk, JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

// 2. Consulta status PIX (chamado a cada 4s enquanto o QR Code está na tela; confirma via webhook OU consulta direta!)
if ($action === 'status_pix') {
    header('Content-Type: application/json; charset=utf-8');
    $codigo = trim((string)($_GET['codigo'] ?? ''));
    $stmt = $conexao->prepare("SELECT * FROM vitrine_reservas WHERE codigo = ? ORDER BY id DESC LIMIT 1");
    $stmt->bind_param("s", $codigo);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row) {
        echo json_encode(['ok' => false, 'status' => 'not_found']);
        $conexao->close();
        exit;
    }

    if ($row['status'] === 'ativa' && $row['pix_status'] === 'approved') {
        echo json_encode(['ok' => true, 'status' => 'approved', 'codigo' => $row['codigo']]);
        $conexao->close();
        exit;
    }

    if ($row['status'] === 'aguardando_pix' && strtotime($row['expira_em']) < time()) {
        @$conexao->query("UPDATE vitrine_reservas SET status = 'expirada', pix_status = 'expired' WHERE id = " . (int)$row['id']);
        echo json_encode(['ok' => true, 'status' => 'expired']);
        $conexao->close();
        exit;
    }

    // Fallback proativo: consulta o gateway diretamente caso o webhook ainda esteja em trânsito
    $gwStatus = vitrineConsultarStatusPixGateway($cfg, $row['pix_gateway'], $row['pix_txid']);
    if ($gwStatus === 'approved') {
        vitrineConfirmarReservaNoErp($conexao, $filial, (int)$row['id'], (float)$row['valor_pix']);
        echo json_encode(['ok' => true, 'status' => 'approved', 'codigo' => $row['codigo']]);
    } elseif ($gwStatus === 'cancelled') {
        @$conexao->query("UPDATE vitrine_reservas SET status = 'cancelada', pix_status = 'cancelled' WHERE id = " . (int)$row['id']);
        echo json_encode(['ok' => true, 'status' => 'cancelled']);
    } else {
        echo json_encode(['ok' => true, 'status' => 'pending']);
    }
    $conexao->close();
    exit;
}

// 3. Criar Reserva (PIX OBRIGATÓRIO — só confirma após pagamento aprovado!)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'reservar') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($cfg['reservas_ativas'])) {
        echo json_encode(['ok' => false, 'erro' => 'Reservas online estão temporariamente pausadas nesta unidade.']);
        $conexao->close();
        exit;
    }

    if (!vitrinePixHabilitado($cfg)) {
        echo json_encode(['ok' => false, 'erro' => 'O pagamento PIX online ainda não está configurado nesta unidade. Utilize o WhatsApp para reservar.']);
        $conexao->close();
        exit;
    }

    $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $tipo = trim((string)($body['tipoquarto'] ?? ''));
    $periodo = trim((string)($body['periodo'] ?? 'Período'));
    $duracao = max(60, (int)($body['duracao_min'] ?? 120));
    $modo = trim((string)($body['modo'] ?? 'agora'));
    $dataAgenda = trim((string)($body['data_entrada'] ?? date('Y-m-d')));
    $horaAgenda = trim((string)($body['horario_entrada'] ?? date('H:i')));
    $nome = substr(trim((string)($body['nome'] ?? '')), 0, 80);
    $tel = substr(trim((string)($body['telefone'] ?? '')), 0, 25);

    if ($tipo === '' || $tel === '') {
        echo json_encode(['ok' => false, 'erro' => 'Informe seu WhatsApp/telefone para continuar.']);
        $conexao->close();
        exit;
    }

    $tsIni = ($modo === 'agendar') ? strtotime("$dataAgenda $horaAgenda:00") : time();
    if (!$tsIni || ($modo === 'agendar' && $tsIni < (time() - 300))) {
        echo json_encode(['ok' => false, 'erro' => 'Escolha uma data e horário futuros para o agendamento.']);
        $conexao->close();
        exit;
    }

    // Valida valor, tarifa especial da data/horário e duração diretamente no banco (nunca confia no navegador)
    $catsServer = carregarCategoriasVitrine($conexao, $tsIni);
    $valorEst = 0.0;
    $tarifaEspecialNome = null;
    foreach ($catsServer as $catS) {
        if (strcasecmp($catS['tipoquarto'], $tipo) === 0) {
            foreach ($catS['periodos'] as $pS) {
                if (strcasecmp($pS['descricao'], $periodo) === 0) {
                    $valorEst = round((float)$pS['valor'], 2);
                    $duracao = max(60, (int)($pS['tempo_minutos'] ?? $duracao));
                    $tarifaEspecialNome = $pS['tarifa_especial'] ?? null;
                    break 2;
                }
            }
            if ($valorEst <= 0 && !empty($catS['periodos'][0])) {
                $valorEst = round((float)$catS['periodos'][0]['valor'], 2);
                $duracao = max(60, (int)($catS['periodos'][0]['tempo_minutos'] ?? $duracao));
                $tarifaEspecialNome = $catS['periodos'][0]['tarifa_especial'] ?? null;
            }
            break;
        }
    }

    if ($valorEst <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível validar o valor desta suíte/período.']);
        $conexao->close();
        exit;
    }

    // Checagem real de conflito com TODAS as reservas do ERP + Vitrine!
    $disp = vitrineEncontrarSuiteDisponivel($conexao, $tipo, $tsIni, $duracao);
    if (empty($disp['disponivel']) || empty($disp['numero_quarto'])) {
        echo json_encode(['ok' => false, 'erro' => $disp['motivo'] ?: 'Sem disponibilidade para esse horário.']);
        $conexao->close();
        exit;
    }

    $numQuarto = (int)$disp['numero_quarto'];
    $codigo = 'RES-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
    $dataEntradaDb = date('Y-m-d', $tsIni);
    $horaEntradaDb = date('H:i:s', $tsIni);
    $dtIniDb = date('Y-m-d H:i:s', $tsIni);
    $dtFimDb = date('Y-m-d H:i:s', $tsIni + ($duracao * 60));

    $gw = $cfg['pix_gateway'];
    $valorPix = vitrineCalcularValorPix($cfg, $valorEst);
    if ($valorPix <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Valor de cobrança PIX inválido. Verifique as configurações de sinal na administração.']);
        $conexao->close();
        exit;
    }

    $expiraEm = date('Y-m-d H:i:s', time() + (15 * 60));

    $descCobranca = "Reserva {$codigo} - {$cfg['nome_exibicao']} ({$tipo} • {$periodo}" . ($tarifaEspecialNome ? " • {$tarifaEspecialNome}" : "") . ")";
    $cob = vitrineCriarCobrancaPix($cfg, $filial, $codigo, $valorPix, $descCobranca, $nome);
    if (empty($cob['ok']) || empty($cob['qr_code'])) {
        echo json_encode(['ok' => false, 'erro' => $cob['erro'] ?? 'Falha ao gerar cobrança PIX. Tente novamente.']);
        $conexao->close();
        exit;
    }
    $pixTxid = $cob['txid'];
    $pixQr = $cob['qr_code'];
    $pixQrB64 = $cob['qr_base64'];

    // NUNCA confirma no ERP antes do pagamento PIX ser aprovado (webhook ou status_pix)!
    $statusInicial = 'aguardando_pix';
    $pixStatusInicial = 'pending';

    $stmtIns = $conexao->prepare("
        INSERT INTO vitrine_reservas (
            codigo, tipoquarto, numero_quarto, periodo, valor_estimado, valor_pix,
            cliente_nome, cliente_telefone, data_entrada, horario_entrada, duracao_min,
            data_hora_entrada, data_hora_fim, pix_gateway, pix_txid, pix_qr_code, pix_qr_base64,
            pix_status, expira_em, status, tarifa_especial
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtIns->bind_param(
        "ssisddssssissssssssss",
        $codigo, $tipo, $numQuarto, $periodo, $valorEst, $valorPix,
        $nome, $tel, $dataEntradaDb, $horaEntradaDb, $duracao,
        $dtIniDb, $dtFimDb, $gw, $pixTxid, $pixQr, $pixQrB64,
        $pixStatusInicial, $expiraEm, $statusInicial, $tarifaEspecialNome
    );
    $stmtIns->execute();
    $stmtIns->close();

    echo json_encode([
        'ok' => true,
        'exige_pix' => true,
        'reserva' => [
            'codigo' => $codigo,
            'tipoquarto' => $tipo,
            'periodo' => $periodo,
            'valor' => $valorEst,
            'valor_pix' => $valorPix,
            'tarifa_especial' => $tarifaEspecialNome,
            'modo' => $modo,
            'chegada_fmt' => ($modo === 'agendar') ? date('d/m/Y \à\s H:i', $tsIni) : ('Agora (retenção até ' . date('H:i', time() + ((int)$cfg['tempo_reserva_min'] * 60)) . ')'),
            'pix_qr_code' => $pixQr,
            'pix_qr_base64' => $pixQrB64
        ]
    ], JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'categorias' => carregarCategoriasVitrine($conexao),
        'atualizado_em' => date('H:i')
    ], JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit;
}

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
            background: radial-gradient(circle at top right, rgba(225, 29, 72, 0.28), transparent 55%),
                        linear-gradient(160deg, #0f172a 0%, #090d16 100%);
            border-bottom: 1px solid var(--card-border);
            padding: 36px 0 28px;
        }
        .hero-badge {
            display: inline-flex; align-items: center; gap: 8px; padding: 5px 13px; border-radius: 999px;
            background: rgba(16, 185, 129, 0.14); border: 1px solid rgba(16, 185, 129, 0.35);
            color: #34d399; font-size: 0.76rem; font-weight: 700;
        }
        .pulse-live {
            width: 8px; height: 8px; border-radius: 50%; background: #10b981;
            box-shadow: 0 0 0 0 rgba(16,185,129,0.7); animation: pulseG 2s infinite;
        }
        @keyframes pulseG { 0%{box-shadow:0 0 0 0 rgba(16,185,129,.7)} 70%{box-shadow:0 0 0 8px rgba(16,185,129,0)} 100%{box-shadow:0 0 0 0 rgba(16,185,129,0)} }
        .suite-showcase {
            background: var(--card-dark); border: 1px solid var(--card-border); border-radius: 20px;
            overflow: hidden; height: 100%; display: flex; flex-direction: column;
            transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .suite-showcase:hover { transform: translateY(-4px); border-color: rgba(255,255,255,0.22); }
        .suite-cover { position: relative; height: 225px; background: linear-gradient(135deg, #1e293b, #0f172a); overflow: hidden; }
        .suite-cover img { width: 100%; height: 100%; object-fit: cover; cursor: zoom-in; }
        .car-nav-btn {
            position: absolute; top: 50%; transform: translateY(-50%);
            width: 30px; height: 30px; border-radius: 50%; border: none;
            background: rgba(9,13,22,0.72); color: #fff;
            display: flex; align-items: center; justify-content: center;
            z-index: 3; cursor: pointer;
        }
        .car-nav-btn:hover { background: rgba(9,13,22,0.92); }
        .car-prev { left: 8px; }
        .car-next { right: 8px; }
        .photo-count-pill {
            position: absolute; top: 12px; right: 12px; z-index: 3;
            padding: 3px 9px; border-radius: 999px;
            background: rgba(9,13,22,0.78); color: #fff;
            font-size: 0.7rem; font-weight: 700; backdrop-filter: blur(6px);
        }
        .suite-cover-placeholder {
            width: 100%; height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center;
            background: radial-gradient(circle at center, rgba(225,29,72,0.22), rgba(15,23,42,0.95)); color: rgba(255,255,255,0.65);
        }
        .avail-badge { position: absolute; top: 12px; left: 12px; padding: 5px 11px; border-radius: 999px; font-size: 0.74rem; font-weight: 800; backdrop-filter: blur(8px); }
        .avail-yes { background: rgba(5, 150, 105, 0.92); color: #fff; }
        .avail-no { background: rgba(71, 85, 105, 0.9); color: #e2e8f0; }
        .price-pill-top {
            position: absolute; bottom: 12px; right: 12px; padding: 6px 12px; border-radius: 12px;
            background: rgba(9, 13, 22, 0.86); border: 1px solid rgba(255,255,255,0.14);
            backdrop-filter: blur(8px); font-weight: 800; font-size: 0.92rem; color: #fff;
        }
        .amenity-chip {
            display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px;
            background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.09); color: #cbd5e1; font-size: 0.73rem; font-weight: 600;
        }
        .period-row {
            display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; border-radius: 10px;
            background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.06); font-size: 0.86rem;
        }
        .btn-accent { background: var(--accent); border: none; color: #fff; font-weight: 700; border-radius: 12px; padding: 11px 16px; }
        .btn-accent:hover { filter: brightness(1.1); color: #fff; }
        .modal-dark { background: #111827; color: #f8fafc; border: 1px solid rgba(255,255,255,0.12); border-radius: 20px; }
        .form-control-dark, .form-select-dark { background: #0f172a; border: 1px solid rgba(255,255,255,0.16); color: #f8fafc; border-radius: 11px; }
        .form-control-dark:focus, .form-select-dark:focus { background: #0f172a; color: #fff; border-color: var(--accent); box-shadow: none; }
        .mode-btn {
            border: 1px solid rgba(255,255,255,0.14); background: rgba(255,255,255,0.05); color: #cbd5e1;
            border-radius: 11px; padding: 9px 10px; font-weight: 700; font-size: 0.82rem; flex: 1;
        }
        .mode-btn.active { background: var(--accent); border-color: var(--accent); color: #fff; }
    </style>
</head>
<body>

<header class="hero-vitrine mb-4">
    <div class="container" style="max-width: 1120px;">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="hero-badge mb-2">
                    <span class="pulse-live"></span>
                    Reserva imediata ou agendada • Direto com o motel
                </div>
                <h1 class="fw-bold mb-1" style="font-size: clamp(1.7rem, 4vw, 2.4rem); letter-spacing: -0.5px;">
                    <?= htmlspecialchars($cfg['nome_exibicao']) ?>
                </h1>
                <p class="text-white-50 mb-0"><?= htmlspecialchars($cfg['slogan']) ?></p>
                <?php if (!empty($cfg['endereco'])): ?>
                    <div class="small text-white-50 mt-2"><i class="bi bi-geo-alt-fill text-danger me-1"></i><?= htmlspecialchars($cfg['endereco']) ?></div>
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

<main class="container" style="max-width: 1120px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="fw-bold mb-0">Nossas Suítes</h5>
            <div class="small text-white-50">Reserve para ir agora ou agende o melhor dia e horário</div>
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

<!-- Lightbox Galeria em Tela Cheia -->
<div class="modal fade" id="modalLightbox" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content modal-dark p-2">
            <div class="modal-header border-0 py-2">
                <div class="fw-bold" id="lbTitulo">Fotos da Suíte</div>
                <div class="ms-auto me-2 small text-white-50" id="lbContador"></div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-1 text-center position-relative">
                <img id="lbImg" src="" alt="Foto" class="img-fluid rounded-3" style="max-height:72vh;object-fit:contain;">
                <button type="button" class="car-nav-btn car-prev" style="width:40px;height:40px;" onclick="navegarLightbox(-1)"><i class="bi bi-chevron-left"></i></button>
                <button type="button" class="car-nav-btn car-next" style="width:40px;height:40px;" onclick="navegarLightbox(1)"><i class="bi bi-chevron-right"></i></button>
            </div>
            <div class="d-flex justify-content-center gap-2 flex-wrap p-2" id="lbThumbs"></div>
        </div>
    </div>
</div>

<!-- Modal Reserva (Imediata ou Agendada + PIX Automático) -->
<div class="modal fade" id="modalReserva" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content modal-dark p-2">
            <div class="modal-header border-0 pb-1">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="resTitulo">Reservar Suíte</h5>
                    <div class="small text-white-50" id="resSubtitulo">Disponibilidade verificada em tempo real</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <!-- Etapa 1: Formulário -->
            <div class="modal-body" id="resFormWrap">
                <form id="formReserva" class="d-grid gap-3">
                    <input type="hidden" id="resTipo">

                    <!-- Seletor Agora vs Agendar -->
                    <div class="d-flex gap-2">
                        <button type="button" class="mode-btn active" id="btnModoAgora" onclick="selecionarModo('agora')">
                            <i class="bi bi-lightning-charge-fill me-1"></i>Chegar Agora
                        </button>
                        <button type="button" class="mode-btn" id="btnModoAgendar" onclick="selecionarModo('agendar')">
                            <i class="bi bi-calendar-event me-1"></i>Agendar Dia/Hora
                        </button>
                    </div>

                    <!-- Campos de Data e Hora (quando Agendar) -->
                    <div class="row g-2 d-none" id="wrapAgenda">
                        <div class="col-6">
                            <label class="form-label small text-white-50 fw-semibold mb-1">Data de Entrada</label>
                            <input type="date" id="resData" class="form-control form-control-dark" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" onchange="checarDisponibilidadeModal()">
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-white-50 fw-semibold mb-1">Horário</label>
                            <input type="time" id="resHora" class="form-control form-control-dark" value="<?= date('H:i', time() + 3600) ?>" onchange="checarDisponibilidadeModal()">
                        </div>
                    </div>

                    <!-- Aviso de Tarifa Especial (quando a data/horário escolhida tem valor diferenciado) -->
                    <div id="boxTarifaEspecial" class="rounded-3 px-3 py-2 small fw-semibold d-none" style="background:rgba(245,158,11,0.16);border:1px solid rgba(245,158,11,0.42);color:#fde68a;"></div>

                    <div>
                        <label class="form-label small text-white-50 fw-semibold mb-1">Período</label>
                        <select id="resPeriodo" class="form-select form-select-dark" onchange="checarDisponibilidadeModal(); atualizarInfoPix();"></select>
                    </div>

                    <!-- Feedback ao vivo de disponibilidade -->
                    <div id="boxDispStatus" class="rounded-3 px-3 py-2 small fw-semibold" style="background:rgba(255,255,255,0.06);"></div>

                    <div>
                        <label class="form-label small text-white-50 fw-semibold mb-1">Seu WhatsApp / Telefone *</label>
                        <input type="tel" id="resTelefone" class="form-control form-control-dark" placeholder="(00) 99999-9999" required>
                    </div>
                    <div>
                        <label class="form-label small text-white-50 fw-semibold mb-1">Nome ou Apelido (opcional)</label>
                        <input type="text" id="resNome" class="form-control form-control-dark" placeholder="Ex: João / Casal">
                    </div>

                    <div id="infoPixResumo" class="rounded-3 px-3 py-2 small d-none" style="background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.3);color:#6ee7b7;"></div>
                    <div id="resErro" class="alert alert-danger py-2 small d-none mb-0"></div>

                    <button type="submit" id="btnConfirmarRes" class="btn btn-accent w-100 py-2">
                        <i class="bi bi-qr-code-scan me-1"></i> Gerar PIX e Reservar
                    </button>
                </form>
            </div>

            <!-- Etapa 2: Pagamento PIX com confirmação automática via Webhook -->
            <div class="modal-body d-none text-center py-3" id="resPixWrap">
                <div class="badge rounded-pill bg-warning text-dark mb-2 px-3 py-2">
                    <span class="spinner-grow spinner-grow-sm me-1"></span> Aguardando pagamento PIX (expira em 15 min)
                </div>
                <div class="fs-4 fw-bold text-success mb-2" id="pixValorLbl">R$ 0,00</div>
                <div class="bg-white p-2 rounded-4 d-inline-block mb-3 shadow">
                    <img id="pixQrImg" src="" alt="QR Code PIX" style="width: 210px; height: 210px;">
                </div>
                <div class="input-group input-group-sm mb-2">
                    <input type="text" id="pixCopiaCola" class="form-control form-control-dark font-monospace small" readonly>
                    <button type="button" class="btn btn-success fw-semibold" onclick="copiarPix()">
                        <i class="bi bi-clipboard-check me-1"></i>Copiar PIX
                    </button>
                </div>
                <div id="pixCopiadoMsg" class="small text-success fw-semibold d-none mb-2">Código PIX copiado! Cole no app do seu banco.</div>
                <div class="small text-white-50">Assim que o pagamento for compensado, sua reserva será confirmada automaticamente na tela!</div>
            </div>

            <!-- Etapa 3: Comprovante Confirmado -->
            <div class="modal-body d-none text-center py-4" id="resSucessoWrap">
                <div class="mb-2"><i class="bi bi-check-circle-fill text-success" style="font-size:3rem;"></i></div>
                <h4 class="fw-bold mb-1">Reserva Confirmada!</h4>
                <div class="small text-white-50 mb-3">Informe este código na portaria:</div>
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
    'pix_habilitado' => vitrinePixHabilitado($cfg),
    'pix_gateway' => $cfg['pix_gateway'],
    'pix_modo_cobranca' => $cfg['pix_modo_cobranca'],
    'pix_valor_sinal' => (float)$cfg['pix_valor_sinal'],
    'whatsapp' => $whatsLimpo,
    'categorias' => $categorias
], JSON_UNESCAPED_UNICODE) ?></script>
<script>
const V = JSON.parse(document.getElementById('vitrine-data').textContent);
let categorias = V.categorias || [];
let modoAtual = 'agora';
let pollPixTimer = null;
let ultimaReserva = null;

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));

function calcularPixLocal(valPeriodo) {
    if (!V.pix_gateway || V.pix_gateway === 'nenhum') return 0;
    if (V.pix_modo_cobranca === 'sinal_fixo' && V.pix_valor_sinal > 0) return Math.min(valPeriodo, V.pix_valor_sinal);
    if (V.pix_modo_cobranca === 'sinal_percentual' && V.pix_valor_sinal > 0) return (valPeriodo * V.pix_valor_sinal) / 100;
    return valPeriodo;
}

let fotoIndicePorCat = {};

function trocarFotoCard(catIdx, delta) {
    const c = categorias[catIdx];
    if (!c || !c.fotos || c.fotos.length < 2) return;
    const atual = fotoIndicePorCat[catIdx] || 0;
    const prox = (atual + delta + c.fotos.length) % c.fotos.length;
    fotoIndicePorCat[catIdx] = prox;
    const img = document.getElementById(`cardImg_${catIdx}`);
    const cnt = document.getElementById(`cardCnt_${catIdx}`);
    if (img) img.src = c.fotos[prox];
    if (cnt) cnt.textContent = `${prox + 1}/${c.fotos.length}`;
}

let lbModal = null, lbFotos = [], lbPos = 0;
function abrirLightbox(catIdx) {
    const c = categorias[catIdx];
    if (!c || !c.fotos || !c.fotos.length) return;
    lbFotos = c.fotos;
    lbPos = fotoIndicePorCat[catIdx] || 0;
    document.getElementById('lbTitulo').textContent = c.titulo;
    atualizarLightbox();
    if (!lbModal) lbModal = new bootstrap.Modal(document.getElementById('modalLightbox'));
    lbModal.show();
}
function navegarLightbox(delta) {
    if (!lbFotos.length) return;
    lbPos = (lbPos + delta + lbFotos.length) % lbFotos.length;
    atualizarLightbox();
}
function atualizarLightbox() {
    document.getElementById('lbImg').src = lbFotos[lbPos];
    document.getElementById('lbContador').textContent = `${lbPos + 1} de ${lbFotos.length}`;
    document.getElementById('lbThumbs').innerHTML = lbFotos.map((u, i) => `
        <img src="${esc(u)}" onclick="lbPos=${i}; atualizarLightbox();" style="width:54px;height:40px;object-fit:cover;border-radius:7px;cursor:pointer;border:2px solid ${i === lbPos ? 'var(--accent)' : 'transparent'};opacity:${i === lbPos ? '1' : '0.6'};">`).join('');
}

function renderizarSuites() {
    const grid = document.getElementById('gridSuites');
    if (!categorias.length) {
        grid.innerHTML = `<div class="col-12"><div class="text-center text-white-50 py-5">Nenhuma categoria disponível.</div></div>`;
        return;
    }

    grid.innerHTML = categorias.map((c, idx) => {
        const disponivel = c.livres_agora > 0;
        const fotos = c.fotos || [];
        const fIdx = Math.min(fotoIndicePorCat[idx] || 0, Math.max(0, fotos.length - 1));
        const multiNav = fotos.length > 1 ? `
            <span class="photo-count-pill" id="cardCnt_${idx}"><i class="bi bi-images me-1"></i>${fIdx + 1}/${fotos.length}</span>
            <button type="button" class="car-nav-btn car-prev" onclick="event.stopPropagation(); trocarFotoCard(${idx}, -1)"><i class="bi bi-chevron-left"></i></button>
            <button type="button" class="car-nav-btn car-next" onclick="event.stopPropagation(); trocarFotoCard(${idx}, 1)"><i class="bi bi-chevron-right"></i></button>
        ` : '';
        const coverHtml = fotos.length > 0
            ? `<img id="cardImg_${idx}" src="${esc(fotos[fIdx])}" alt="${esc(c.titulo)}" loading="lazy" onclick="abrirLightbox(${idx})">${multiNav}`
            : `<div class="suite-cover-placeholder"><i class="bi bi-stars fs-1 mb-1"></i><span class="small fw-semibold">${esc(c.titulo)}</span></div>`;

        const availHtml = disponivel
            ? `<span class="avail-badge avail-yes"><i class="bi bi-check-circle-fill me-1"></i>${c.livres_agora} livre(s) agora</span>`
            : `<span class="avail-badge avail-no"><i class="bi bi-calendar-check me-1"></i>Agende para depois</span>`;

        const amenHtml = (c.comodidades || []).map(a => `<span class="amenity-chip"><i class="bi bi-check2 text-info"></i>${esc(a)}</span>`).join('');
        const tarifaBadgeCard = c.tarifa_ativa
            ? `<div class="mb-2"><span class="badge rounded-pill" style="background:rgba(245,158,11,0.18);color:#fde68a;border:1px solid rgba(245,158,11,0.4);font-size:0.72rem;"><i class="bi bi-stars me-1"></i>Tarifa Especial: ${esc(c.tarifa_ativa)}</span></div>`
            : '';
        const perHtml = (c.periodos || []).map(p => {
            const temDif = p.tarifa_especial && p.valor_base !== undefined && Math.abs(Number(p.valor) - Number(p.valor_base)) > 0.009;
            return `
            <div class="period-row">
                <span class="text-white-50 fw-medium">${esc(p.descricao)}</span>
                <span class="d-flex align-items-center gap-2">
                    ${temDif ? `<small class="text-white-50 text-decoration-line-through">${fmtBRL(p.valor_base)}</small>` : ''}
                    <strong class="${p.tarifa_especial ? 'text-warning' : 'text-white'}">${fmtBRL(p.valor)}</strong>
                </span>
            </div>`;
        }).join('');

        let botoes = '';
        if (V.reservas_ativas && V.pix_habilitado) {
            if (disponivel) {
                botoes = `
                    <div class="d-flex gap-2 mt-3">
                        <button type="button" class="btn btn-accent flex-grow-1" onclick="abrirReserva(${idx}, 'agora')"><i class="bi bi-lightning-charge-fill me-1"></i>Ir Agora</button>
                        <button type="button" class="btn btn-outline-light rounded-3 fw-semibold" onclick="abrirReserva(${idx}, 'agendar')" title="Agendar outro dia/horário"><i class="bi bi-calendar-event"></i></button>
                    </div>`;
            } else {
                botoes = `<button type="button" class="btn btn-accent w-100 mt-3" onclick="abrirReserva(${idx}, 'agendar')"><i class="bi bi-calendar-event me-1"></i>Agendar Dia / Horário</button>`;
            }
        } else if (V.whatsapp) {
            const msgW = encodeURIComponent(`Olá! Gostaria de consultar/reservar a ${c.titulo}.`);
            botoes = `<a href="https://wa.me/55${encodeURIComponent(V.whatsapp)}?text=${msgW}" target="_blank" class="btn btn-success w-100 mt-3 rounded-3 fw-semibold"><i class="bi bi-whatsapp me-1"></i>Reservar pelo WhatsApp</a>`;
        } else {
            botoes = `<button type="button" class="btn btn-secondary w-100 mt-3 rounded-3" disabled>Consulte na Portaria</button>`;
        }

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
                        ${tarifaBadgeCard}
                        <p class="small text-white-50 mb-3">${esc(c.descricao)}</p>
                        <div class="d-flex flex-wrap gap-1 mb-3">${amenHtml}</div>
                        <div class="d-grid gap-2 mt-auto">${perHtml}</div>
                        ${botoes}
                    </div>
                </div>
            </div>`;
    }).join('');
}

let modalRes = null;
function abrirReserva(idx, modoInicial = 'agora') {
    if (pollPixTimer) { clearInterval(pollPixTimer); pollPixTimer = null; }
    const c = categorias[idx];
    if (!c) return;
    document.getElementById('resTitulo').textContent = 'Reservar ' + c.titulo;
    document.getElementById('resTipo').value = c.tipoquarto;
    document.getElementById('resErro').classList.add('d-none');
    document.getElementById('resFormWrap').classList.remove('d-none');
    document.getElementById('resPixWrap').classList.add('d-none');
    document.getElementById('resSucessoWrap').classList.add('d-none');

    const sel = document.getElementById('resPeriodo');
    popularSelectPeriodos(c.periodos || [], null);

    selecionarModo(modoInicial);
    atualizarInfoPix();

    if (!modalRes) {
        const el = document.getElementById('modalReserva');
        el.addEventListener('hidden.bs.modal', () => {
            if (pollPixTimer) { clearInterval(pollPixTimer); pollPixTimer = null; }
        });
        modalRes = new bootstrap.Modal(el);
    }
    modalRes.show();
}

function selecionarModo(modo) {
    modoAtual = modo;
    document.getElementById('btnModoAgora').classList.toggle('active', modo === 'agora');
    document.getElementById('btnModoAgendar').classList.toggle('active', modo === 'agendar');
    document.getElementById('wrapAgenda').classList.toggle('d-none', modo !== 'agendar');
    checarDisponibilidadeModal();
}

function popularSelectPeriodos(lista, preservarValor) {
    const sel = document.getElementById('resPeriodo');
    if (!sel || !Array.isArray(lista) || !lista.length) return;
    sel.innerHTML = lista.map(p => {
        const tag = p.tarifa_especial ? ` (${esc(p.tarifa_especial)})` : '';
        return `<option value="${esc(p.descricao)}" data-valor="${p.valor}" data-valor-base="${p.valor_base ?? p.valor}" data-duracao="${p.tempo_minutos || 120}" data-tarifa="${esc(p.tarifa_especial || '')}">${esc(p.descricao)} — ${fmtBRL(p.valor)}${tag}</option>`;
    }).join('');
    if (preservarValor) {
        const existe = Array.from(sel.options).some(o => o.value === preservarValor);
        if (existe) sel.value = preservarValor;
    }
}

function atualizarInfoPix() {
    const box = document.getElementById('infoPixResumo');
    const boxTar = document.getElementById('boxTarifaEspecial');
    const sel = document.getElementById('resPeriodo');
    const opt = sel.options[sel.selectedIndex];
    const val = opt ? Number(opt.dataset.valor || 0) : 0;
    const valBase = opt ? Number(opt.dataset.valorBase || val) : val;
    const tarifaNome = opt ? (opt.dataset.tarifa || '') : '';

    if (boxTar) {
        if (tarifaNome) {
            const comp = Math.abs(val - valBase) > 0.009
                ? ` <span class="text-white-50 fw-normal">(normal ${fmtBRL(valBase)} → </span><strong class="text-warning">${fmtBRL(val)}</strong><span class="text-white-50 fw-normal">)</span>`
                : '';
            boxTar.innerHTML = `<i class="bi bi-stars me-1"></i>Tarifa Especial: <strong>${esc(tarifaNome)}</strong>${comp}`;
            boxTar.classList.remove('d-none');
        } else {
            boxTar.classList.add('d-none');
        }
    }

    const pix = calcularPixLocal(val);
    if (pix > 0) {
        box.innerHTML = `<i class="bi bi-qr-code-scan me-1"></i>Confirmação automática via <strong>PIX de ${fmtBRL(pix)}</strong> na próxima tela.`;
        box.classList.remove('d-none');
    } else {
        box.classList.add('d-none');
    }
}

async function checarDisponibilidadeModal() {
    const box = document.getElementById('boxDispStatus');
    const btn = document.getElementById('btnConfirmarRes');
    const sel = document.getElementById('resPeriodo');
    const valorSelecionadoAntes = sel.value;
    const opt = sel.options[sel.selectedIndex];
    const dur = opt ? Number(opt.dataset.duracao || 120) : 120;

    box.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Verificando disponibilidade e valores...';
    box.style.color = '#94a3b8';

    const params = new URLSearchParams({
        filial: V.filial,
        action: 'checar_disponibilidade',
        tipoquarto: document.getElementById('resTipo').value,
        modo: modoAtual,
        data: document.getElementById('resData').value,
        hora: document.getElementById('resHora').value,
        duracao: dur
    });

    try {
        const d = await fetch('vitrine.php?' + params.toString()).then(r => r.json());
        if (Array.isArray(d.periodos) && d.periodos.length) {
            popularSelectPeriodos(d.periodos, valorSelecionadoAntes);
            atualizarInfoPix();
        }
        if (d.disponivel) {
            box.innerHTML = `<i class="bi bi-check-circle-fill text-success me-1"></i>Disponível! (${d.qtd_disponiveis} suíte(s) livre(s) para este horário)`;
            box.style.color = '#6ee7b7';
            btn.disabled = false;
        } else {
            box.innerHTML = `<i class="bi bi-x-circle-fill text-danger me-1"></i>${esc(d.motivo || 'Sem disponibilidade neste horário.')}`;
            box.style.color = '#fca5a5';
            btn.disabled = true;
        }
    } catch (_) {
        box.innerHTML = 'Não foi possível verificar agora.';
    }
}

function mostrarComprovante(r) {
    document.getElementById('resFormWrap').classList.add('d-none');
    document.getElementById('resPixWrap').classList.add('d-none');
    document.getElementById('resSucessoWrap').classList.remove('d-none');
    document.getElementById('sucCodigo').textContent = r.codigo;
    const tagTar = r.tarifa_especial ? `<br><span class="text-warning fw-semibold">★ Tarifa Especial: ${esc(r.tarifa_especial)}</span>` : '';
    document.getElementById('sucDetalhes').innerHTML =
        `Categoria <strong>${esc(r.tipoquarto)}</strong> • ${esc(r.periodo)} (${fmtBRL(r.valor)})${tagTar}<br>` +
        `Entrada: <strong>${esc(r.chegada_fmt)}</strong>` +
        (r.valor_pix > 0 ? `<br><span class="text-success fw-semibold">PIX de ${fmtBRL(r.valor_pix)} confirmado!</span>` : '');

    const btnW = document.getElementById('btnWhatsReserva');
    if (btnW && V.whatsapp) {
        const msg = encodeURIComponent(`Olá! Fiz a reserva online ${r.codigo} para a Suíte ${r.tipoquarto} (${r.periodo}) - Entrada: ${r.chegada_fmt}.`);
        btnW.href = `https://wa.me/55${V.whatsapp}?text=${msg}`;
    }
    atualizarDisponibilidade();
}

function iniciarPollingPix(codigo) {
    if (pollPixTimer) clearInterval(pollPixTimer);
    pollPixTimer = setInterval(async () => {
        try {
            const st = await fetch(`vitrine.php?filial=${encodeURIComponent(V.filial)}&action=status_pix&codigo=${encodeURIComponent(codigo)}`).then(r => r.json());
            if (st.status === 'approved') {
                clearInterval(pollPixTimer);
                pollPixTimer = null;
                mostrarComprovante(ultimaReserva);
            } else if (st.status === 'expired' || st.status === 'cancelled') {
                clearInterval(pollPixTimer);
                pollPixTimer = null;
                alert('O tempo do PIX expirou. Caso deseje, faça uma nova reserva.');
                if (modalRes) modalRes.hide();
            }
        } catch (_) {}
    }, 4000);
}

function copiarPix() {
    const val = document.getElementById('pixCopiaCola').value;
    navigator.clipboard.writeText(val).then(() => {
        document.getElementById('pixCopiadoMsg').classList.remove('d-none');
    });
}

document.getElementById('formReserva').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('btnConfirmarRes');
    const erroEl = document.getElementById('resErro');
    erroEl.classList.add('d-none');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Processando...';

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
                duracao_min: opt ? Number(opt.dataset.duracao || 120) : 120,
                modo: modoAtual,
                data_entrada: document.getElementById('resData').value,
                horario_entrada: document.getElementById('resHora').value,
                nome: document.getElementById('resNome').value,
                telefone: document.getElementById('resTelefone').value
            })
        }).then(r => r.json());

        if (!resp.ok) {
            erroEl.textContent = resp.erro || 'Não foi possível concluir a reserva.';
            erroEl.classList.remove('d-none');
            return;
        }

        ultimaReserva = resp.reserva;
        if (!resp.exige_pix || !resp.reserva?.pix_qr_code) {
            erroEl.textContent = 'Não foi possível gerar o QR Code PIX. A reserva não foi confirmada.';
            erroEl.classList.remove('d-none');
            return;
        }
        document.getElementById('resFormWrap').classList.add('d-none');
        document.getElementById('resPixWrap').classList.remove('d-none');
        document.getElementById('pixValorLbl').textContent = fmtBRL(resp.reserva.valor_pix);
        document.getElementById('pixCopiaCola').value = resp.reserva.pix_qr_code || '';
        document.getElementById('pixCopiadoMsg').classList.add('d-none');
        const imgEl = document.getElementById('pixQrImg');
        if (resp.reserva.pix_qr_base64) {
            imgEl.src = 'data:image/png;base64,' + resp.reserva.pix_qr_base64;
        } else {
            imgEl.src = 'https://api.qrserver.com/v1/create-qr-code/?size=240x240&data=' + encodeURIComponent(resp.reserva.pix_qr_code || '');
        }
        iniciarPollingPix(resp.reserva.codigo);
    } catch (err) {
        erroEl.textContent = 'Erro de conexão. Tente novamente.';
        erroEl.classList.remove('d-none');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-qr-code-scan me-1"></i> Gerar PIX e Reservar';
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
