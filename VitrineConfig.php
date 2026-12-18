<?php
date_default_timezone_set('America/Sao_Paulo');
include 'verificar_acesso.php';
require_once __DIR__ . '/vitrine_helper.php';

if (!isset($_COOKIE["usuario_filial"])) {
    header("Location: index.php");
    exit();
}

$filial = strtolower(trim($_COOKIE["usuario_filial"]));
$conexao = vitrineConectarFilial($filial);
if (!$conexao || $conexao->connect_error) {
    die("Erro ao conectar ao banco da filial.");
}

verificarCookie($conexao, basename($_SERVER['PHP_SELF']));
verificarCargoUsuario(['admin']);
vitrineGarantirTabelas($conexao);

// Salvar via AJAX POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $acao = $body['acao'] ?? '';

    if ($acao === 'salvar_config') {
        $stmt = $conexao->prepare("
            INSERT INTO vitrine_config (id, nome_exibicao, slogan, whatsapp, endereco, maps_url, cor_destaque, tempo_reserva_min, reservas_ativas)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                nome_exibicao=VALUES(nome_exibicao), slogan=VALUES(slogan), whatsapp=VALUES(whatsapp),
                endereco=VALUES(endereco), maps_url=VALUES(maps_url), cor_destaque=VALUES(cor_destaque),
                tempo_reserva_min=VALUES(tempo_reserva_min), reservas_ativas=VALUES(reservas_ativas)
        ");
        $nome = trim((string)($body['nome_exibicao'] ?? ''));
        $slogan = trim((string)($body['slogan'] ?? ''));
        $whats = trim((string)($body['whatsapp'] ?? ''));
        $end = trim((string)($body['endereco'] ?? ''));
        $maps = trim((string)($body['maps_url'] ?? ''));
        $cor = trim((string)($body['cor_destaque'] ?? '#e11d48'));
        $tempo = max(10, (int)($body['tempo_reserva_min'] ?? 30));
        $ativas = !empty($body['reservas_ativas']) ? 1 : 0;
        $stmt->bind_param("ssssssii", $nome, $slogan, $whats, $end, $maps, $cor, $tempo, $ativas);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['ok' => $ok]);
        $conexao->close();
        exit;
    }

    if ($acao === 'salvar_pix') {
        $gw = in_array($body['pix_gateway'] ?? '', ['nenhum', 'mercadopago'], true) ? $body['pix_gateway'] : 'nenhum';
        $modo = in_array($body['pix_modo_cobranca'] ?? '', ['integral', 'sinal_fixo', 'sinal_percentual'], true) ? $body['pix_modo_cobranca'] : 'integral';
        $sinal = (float)str_replace(',', '.', (string)($body['pix_valor_sinal'] ?? '0'));
        $mpToken = trim((string)($body['mp_access_token'] ?? ''));
        $secret = trim((string)($body['webhook_secret'] ?? ''));

        // Mantém token existente caso o usuário deixe o campo mascarado
        $atual = vitrineCarregarConfig($conexao, $filial);
        if ($mpToken === '********') $mpToken = $atual['mp_access_token'];
        if ($secret === '') $secret = $atual['webhook_secret'];

        $stmt = $conexao->prepare("
            INSERT INTO vitrine_config (id, pix_gateway, pix_modo_cobranca, pix_valor_sinal, mp_access_token, webhook_secret)
            VALUES (1, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                pix_gateway=VALUES(pix_gateway), pix_modo_cobranca=VALUES(pix_modo_cobranca),
                pix_valor_sinal=VALUES(pix_valor_sinal), mp_access_token=VALUES(mp_access_token),
                webhook_secret=VALUES(webhook_secret)
        ");
        $stmt->bind_param("ssdss", $gw, $modo, $sinal, $mpToken, $secret);
        $ok = $stmt->execute();
        $stmt->close();

        $novaUrl = vitrineUrlWebhook($filial, 'mercadopago', $secret);
        echo json_encode(['ok' => $ok, 'webhook_url' => $novaUrl]);
        $conexao->close();
        exit;
    }

    if ($acao === 'salvar_categoria') {
        $tipo = trim((string)($body['tipoquarto'] ?? ''));
        $titulo = trim((string)($body['titulo_exibicao'] ?? ''));
        $desc = trim((string)($body['descricao'] ?? ''));
        $comod = trim((string)($body['comodidades'] ?? ''));
        $ordem = (int)($body['ordem'] ?? 0);
        $visivel = !empty($body['visivel']) ? 1 : 0;

        $stmt = $conexao->prepare("
            INSERT INTO vitrine_categorias (tipoquarto, titulo_exibicao, descricao, comodidades, ordem, visivel)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                titulo_exibicao=VALUES(titulo_exibicao), descricao=VALUES(descricao),
                comodidades=VALUES(comodidades), ordem=VALUES(ordem), visivel=VALUES(visivel)
        ");
        $stmt->bind_param("ssssii", $tipo, $titulo, $desc, $comod, $ordem, $visivel);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['ok' => $ok]);
        $conexao->close();
        exit;
    }

    if ($acao === 'salvar_tarifa_especial') {
        $idTarifa = (int)($body['id'] ?? 0);
        $nome = substr(trim((string)($body['nome'] ?? '')), 0, 120);
        $dtIniRaw = str_replace('T', ' ', trim((string)($body['data_hora_inicio'] ?? '')));
        $dtFimRaw = str_replace('T', ' ', trim((string)($body['data_hora_fim'] ?? '')));
        $tipoQ = substr(trim((string)($body['tipoquarto'] ?? '')), 0, 80);
        $perQ = substr(trim((string)($body['periodo'] ?? '')), 0, 80);
        $modoAj = in_array($body['modo_ajuste'] ?? '', ['percentual', 'acrescimo', 'fixo'], true) ? $body['modo_ajuste'] : 'percentual';
        $aplicarEm = in_array($body['aplicar_em'] ?? '', ['todos', 'somente_reservas', 'somente_vitrine'], true) ? $body['aplicar_em'] : 'todos';
        $valStr = str_replace(['R$', ' ', '%'], '', (string)($body['valor_ajuste'] ?? '0'));
        if (strpos($valStr, ',') !== false && strpos($valStr, '.') !== false) {
            $valStr = str_replace('.', '', $valStr);
        }
        $valAj = round((float)str_replace(',', '.', $valStr), 2);
        $ativo = isset($body['ativo']) ? (!empty($body['ativo']) ? 1 : 0) : 1;

        $tsIni = strtotime($dtIniRaw);
        $tsFim = strtotime($dtFimRaw);
        if ($nome === '') {
            echo json_encode(['ok' => false, 'erro' => 'Informe um nome para a data especial (ex: Ano Novo Madrugada).']);
            $conexao->close();
            exit;
        }
        if (!$tsIni || !$tsFim || $tsFim <= $tsIni) {
            echo json_encode(['ok' => false, 'erro' => 'A data/hora final deve ser maior que a data/hora inicial.']);
            $conexao->close();
            exit;
        }
        if ($modoAj === 'fixo' && $valAj <= 0) {
            echo json_encode(['ok' => false, 'erro' => 'Informe um valor fixo maior que zero.']);
            $conexao->close();
            exit;
        }

        $dtIniDb = date('Y-m-d H:i:s', $tsIni);
        $dtFimDb = date('Y-m-d H:i:s', $tsFim);

        if ($idTarifa > 0) {
            $stmt = $conexao->prepare("
                UPDATE vitrine_tarifas_especiais
                SET nome=?, data_hora_inicio=?, data_hora_fim=?, tipoquarto=?, periodo=?, modo_ajuste=?, valor_ajuste=?, aplicar_em=?, ativo=?
                WHERE id=?
            ");
            $stmt->bind_param("ssssssdsii", $nome, $dtIniDb, $dtFimDb, $tipoQ, $perQ, $modoAj, $valAj, $aplicarEm, $ativo, $idTarifa);
        } else {
            $stmt = $conexao->prepare("
                INSERT INTO vitrine_tarifas_especiais (nome, data_hora_inicio, data_hora_fim, tipoquarto, periodo, modo_ajuste, valor_ajuste, aplicar_em, ativo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("ssssssdsi", $nome, $dtIniDb, $dtFimDb, $tipoQ, $perQ, $modoAj, $valAj, $aplicarEm, $ativo);
        }
        $ok = $stmt->execute();
        $stmt->close();

        $tarifasAtualizadas = vitrineListarTarifasEspeciais($conexao, false);
        echo json_encode(['ok' => $ok, 'tarifas' => $tarifasAtualizadas], JSON_UNESCAPED_UNICODE);
        $conexao->close();
        exit;
    }

    if ($acao === 'alternar_tarifa_especial') {
        $idTarifa = (int)($body['id'] ?? 0);
        $ativo = !empty($body['ativo']) ? 1 : 0;
        $stmt = $conexao->prepare("UPDATE vitrine_tarifas_especiais SET ativo = ? WHERE id = ?");
        $stmt->bind_param("ii", $ativo, $idTarifa);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['ok' => $ok, 'tarifas' => vitrineListarTarifasEspeciais($conexao, false)], JSON_UNESCAPED_UNICODE);
        $conexao->close();
        exit;
    }

    if ($acao === 'excluir_tarifa_especial') {
        $idTarifa = (int)($body['id'] ?? 0);
        $stmt = $conexao->prepare("DELETE FROM vitrine_tarifas_especiais WHERE id = ?");
        $stmt->bind_param("i", $idTarifa);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['ok' => $ok, 'tarifas' => vitrineListarTarifasEspeciais($conexao, false)], JSON_UNESCAPED_UNICODE);
        $conexao->close();
        exit;
    }

    echo json_encode(['ok' => false, 'erro' => 'Ação inválida']);
    $conexao->close();
    exit;
}

$cfg = vitrineCarregarConfig($conexao, $filial);

$metaMap = [];
$resMeta = @$conexao->query("SELECT * FROM vitrine_categorias");
if ($resMeta) {
    while ($m = $resMeta->fetch_assoc()) $metaMap[strtolower(trim($m['tipoquarto']))] = $m;
}

$categorias = [];
$resTipos = $conexao->query("SELECT DISTINCT COALESCE(NULLIF(TRIM(tipoquarto), ''), 'Padrão') AS tipo, COUNT(*) AS qtd FROM quartos GROUP BY tipo ORDER BY MIN(valorquarto) ASC");
if ($resTipos) {
    $i = 0;
    while ($t = $resTipos->fetch_assoc()) {
        $tipo = $t['tipo'];
        $m = $metaMap[strtolower(trim($tipo))] ?? null;
        $fotos = [];
        if ($m && !empty($m['fotos_json'])) {
            $arr = json_decode($m['fotos_json'], true);
            if (is_array($arr)) $fotos = array_values(array_filter($arr));
        }
        $categorias[] = [
            'tipoquarto' => $tipo,
            'qtd' => (int)$t['qtd'],
            'titulo_exibicao' => ($m && !empty($m['titulo_exibicao'])) ? $m['titulo_exibicao'] : ('Suíte ' . ucfirst($tipo)),
            'descricao' => ($m && !empty($m['descricao'])) ? $m['descricao'] : '',
            'comodidades' => ($m && !empty($m['comodidades'])) ? $m['comodidades'] : 'Garagem Privativa, Ar-Condicionado, Wi-Fi Grátis, Smart TV',
            'fotos' => $fotos,
            'ordem' => $m ? (int)$m['ordem'] : ($i + 1),
            'visivel' => $m ? (int)$m['visivel'] : 1
        ];
        $i++;
    }
}

$periodosDisponiveis = [];
$chkPerCfg = @$conexao->query("SHOW TABLES LIKE 'periodos_quarto'");
if ($chkPerCfg && $chkPerCfg->num_rows > 0) {
    $resPerCfg = @$conexao->query("SELECT TRIM(descricao) AS d FROM periodos_quarto WHERE COALESCE(TRIM(descricao), '') <> '' GROUP BY TRIM(descricao) ORDER BY MIN(ordem) ASC, d ASC");
    if ($resPerCfg) {
        while ($pr = $resPerCfg->fetch_assoc()) {
            $periodosDisponiveis[] = $pr['d'];
        }
    }
}
if (empty($periodosDisponiveis)) {
    $periodosDisponiveis = ['Período', 'Pernoite'];
}

$tarifasEspeciais = vitrineListarTarifasEspeciais($conexao, false);

$reservas = [];
$resR = @$conexao->query("SELECT * FROM vitrine_reservas ORDER BY criado_em DESC LIMIT 30");
if ($resR) {
    while ($r = $resR->fetch_assoc()) $reservas[] = $r;
}
$conexao->close();

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'motelinteligente.com';
$linkPublico = $scheme . '://' . $host . '/vitrine.php?filial=' . urlencode($filial);
$webhookMp = vitrineUrlWebhook($filial, 'mercadopago', $cfg['webhook_secret']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vitrine &amp; Reservas Online - <?= htmlspecialchars(ucfirst($filial)) ?></title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; background: #f4f7fb; color: #0f172a; }
        .main-container { max-width: 1120px; margin: 0 auto; }
        .hero-box {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff; border-radius: 18px; padding: 20px 24px;
            box-shadow: 0 14px 32px -14px rgba(15, 23, 42, 0.42);
        }
        .panel-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
            padding: 18px 20px; box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.12);
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:40px;height:40px;background:rgba(225,29,72,0.24);color:#fb7185;">
                    <i class="bi bi-shop-window fs-5"></i>
                </div>
                <div>
                    <h5 class="mb-0 fw-bold">Vitrine Online &amp; Reservas Próprias</h5>
                    <div class="small text-white-50">Agendamento com checagem de conflitos + PIX automático • Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong></div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" onclick="copiarTexto(LINK_PUBLICO, 'Link da vitrine copiado!')">
                    <i class="bi bi-link-45deg me-1"></i> Copiar Link Público
                </button>
                <a href="vitrine.php?filial=<?= urlencode($filial) ?>" target="_blank" class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold">
                    <i class="bi bi-box-arrow-up-right me-1"></i> Abrir Vitrine
                </a>
            </div>
        </div>
    </div>

    <!-- Bloco 1: Identidade da Vitrine -->
    <div class="panel-card mb-3">
        <h6 class="fw-bold mb-3"><i class="bi bi-sliders text-primary me-1"></i> Identidade da Vitrine Pública</h6>
        <form id="formConfigVitrine" class="row g-3">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold text-muted mb-1">Nome do Motel na Vitrine</label>
                <input type="text" id="cfgNome" class="form-control form-control-sm" value="<?= htmlspecialchars($cfg['nome_exibicao']) ?>">
            </div>
            <div class="col-12 col-md-7">
                <label class="form-label small fw-semibold text-muted mb-1">Slogan / Frase de Destaque</label>
                <input type="text" id="cfgSlogan" class="form-control form-control-sm" value="<?= htmlspecialchars($cfg['slogan']) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">WhatsApp (com DDD)</label>
                <input type="text" id="cfgWhats" class="form-control form-control-sm" placeholder="45999998888" value="<?= htmlspecialchars($cfg['whatsapp']) ?>">
            </div>
            <div class="col-6 col-md-5">
                <label class="form-label small fw-semibold text-muted mb-1">Endereço</label>
                <input type="text" id="cfgEnd" class="form-control form-control-sm" value="<?= htmlspecialchars($cfg['endereco']) ?>">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Link Google Maps</label>
                <input type="url" id="cfgMaps" class="form-control form-control-sm" placeholder="https://maps.google.com/..." value="<?= htmlspecialchars($cfg['maps_url']) ?>">
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Cor Destaque</label>
                <input type="color" id="cfgCor" class="form-control form-control-sm form-control-color w-100" value="<?= htmlspecialchars($cfg['cor_destaque']) ?>">
            </div>
            <div class="col-4 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">Segurar Reserva (min)</label>
                <input type="number" id="cfgTempo" class="form-control form-control-sm" min="10" max="120" value="<?= (int)$cfg['tempo_reserva_min'] ?>">
            </div>
            <div class="col-4 col-md-4 d-flex align-items-end">
                <div class="form-check form-switch mb-1">
                    <input class="form-check-input" type="checkbox" id="cfgAtivas" <?= !empty($cfg['reservas_ativas']) ? 'checked' : '' ?>>
                    <label class="form-check-label small fw-semibold" for="cfgAtivas">Reservas Online Ativas</label>
                </div>
            </div>
            <div class="col-12 col-md-3 d-flex align-items-end justify-content-md-end">
                <button type="submit" class="btn btn-sm btn-primary rounded-pill px-4 fw-semibold w-100">
                    <i class="bi bi-check-lg me-1"></i> Salvar Identidade
                </button>
            </div>
        </form>
    </div>

    <!-- Bloco 2: Pagamento PIX + Webhook (Mercado Pago) -->
    <div class="panel-card mb-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-qr-code-scan text-success me-1"></i> Pagamento PIX Obrigatório &amp; Webhook das Reservas</h6>
                <div class="small text-muted">Reservas online só são confirmadas após pagamento PIX aprovado via Webhook (Mercado Pago)</div>
            </div>
        </div>

        <?php if (!vitrinePixHabilitado($cfg)): ?>
            <div class="alert alert-warning py-2 px-3 small mb-3">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>PIX ainda não configurado:</strong> nenhuma reserva online será confirmada sem pagamento. Selecione <strong>Mercado Pago</strong> abaixo e informe seu Access Token para liberar os botões de reserva com PIX na vitrine (enquanto isso, a vitrine direciona o cliente para o WhatsApp).
            </div>
        <?php endif; ?>

        <form id="formPixVitrine" class="row g-3">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Gateway PIX</label>
                <select id="pixGateway" class="form-select form-select-sm fw-semibold" onchange="alternarCamposPix()">
                    <option value="nenhum" <?= $cfg['pix_gateway'] !== 'mercadopago' ? 'selected' : '' ?>>Desativado (somente WhatsApp, sem reserva direta)</option>
                    <option value="mercadopago" <?= $cfg['pix_gateway'] === 'mercadopago' ? 'selected' : '' ?>>Mercado Pago (PIX Automático Obrigatório)</option>
                </select>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Valor Cobrado no PIX</label>
                <select id="pixModo" class="form-select form-select-sm" onchange="alternarCamposPix()">
                    <option value="integral" <?= $cfg['pix_modo_cobranca'] === 'integral' ? 'selected' : '' ?>>Valor integral do período (100%)</option>
                    <option value="sinal_fixo" <?= $cfg['pix_modo_cobranca'] === 'sinal_fixo' ? 'selected' : '' ?>>Sinal fixo (R$)</option>
                    <option value="sinal_percentual" <?= $cfg['pix_modo_cobranca'] === 'sinal_percentual' ? 'selected' : '' ?>>Sinal percentual (%)</option>
                </select>
            </div>
            <div class="col-6 col-md-4" id="wrapSinalValor">
                <label class="form-label small fw-semibold text-muted mb-1" id="lblSinalValor">Valor do Sinal (R$ ou %)</label>
                <input type="text" id="pixSinal" class="form-control form-control-sm" value="<?= number_format((float)$cfg['pix_valor_sinal'], 2, ',', '') ?>">
            </div>

            <!-- Campos Mercado Pago -->
            <div class="col-12 <?= $cfg['pix_gateway'] === 'mercadopago' ? '' : 'd-none' ?>" id="boxMercadoPago">
                <div class="p-3 rounded-4 bg-light border">
                    <div class="fw-bold small text-primary mb-2"><i class="bi bi-wallet2 me-1"></i>Credenciais Mercado Pago</div>
                    <div class="row g-2">
                        <div class="col-12 col-md-7">
                            <label class="small text-muted fw-semibold">Access Token de Produção (APP_USR-...)</label>
                            <input type="password" id="mpToken" class="form-control form-control-sm" placeholder="APP_USR-..." value="<?= !empty($cfg['mp_access_token']) ? '********' : '' ?>">
                        </div>
                        <div class="col-12 col-md-5">
                            <label class="small text-muted fw-semibold">Chave Secreta do Webhook (editável)</label>
                            <input type="text" id="whSecretMp" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($cfg['webhook_secret']) ?>">
                        </div>
                        <div class="col-12">
                            <label class="small text-muted fw-semibold">URL do Webhook (enviada automaticamente em cada cobrança, mas você também pode cadastrar no painel MP)</label>
                            <div class="input-group input-group-sm">
                                <input type="text" id="urlWhMp" class="form-control font-monospace bg-white" readonly value="<?= htmlspecialchars($webhookMp) ?>">
                                <button type="button" class="btn btn-outline-primary" onclick="copiarTexto(document.getElementById('urlWhMp').value, 'URL Webhook Mercado Pago copiada!')">Copiar</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 text-end">
                <button type="submit" class="btn btn-sm btn-success rounded-pill px-4 fw-semibold">
                    <i class="bi bi-shield-lock me-1"></i> Salvar Configuração PIX &amp; Webhook
                </button>
            </div>
        </form>
    </div>

    <!-- Bloco 2.5: Datas Especiais & Tarifas de Pico -->
    <div class="panel-card mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-calendar-heart-fill text-warning me-1"></i> Datas Especiais &amp; Tarifas de Pico</h6>
                <div class="small text-muted">Defina valores diferenciados por data e horário (ex.: Ano Novo madrugada 01/01 00:00 às 08:00, Dia dos Namorados, feriados). Regras específicas por suíte/período têm prioridade sobre regras gerais.</div>
            </div>
        </div>

        <form id="formTarifaEspecial" class="row g-2 p-3 rounded-4 bg-light border mb-3">
            <input type="hidden" id="teId" value="0">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Nome da Data / Evento *</label>
                <input type="text" id="teNome" class="form-control form-control-sm" placeholder="Ex: Ano Novo (Madrugada Pico)" required>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Início (Data e Hora) *</label>
                <input type="datetime-local" id="teInicio" class="form-control form-control-sm" required>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Fim (Data e Hora) *</label>
                <input type="datetime-local" id="teFim" class="form-control form-control-sm" required>
            </div>

            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Categoria de Suíte</label>
                <select id="teTipo" class="form-select form-select-sm">
                    <option value="">Todas as suítes</option>
                    <?php foreach ($categorias as $c): ?>
                        <option value="<?= htmlspecialchars($c['tipoquarto']) ?>"><?= htmlspecialchars($c['titulo_exibicao']) ?> (<?= htmlspecialchars($c['tipoquarto']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Período</label>
                <select id="tePeriodo" class="form-select form-select-sm">
                    <option value="">Todos os períodos</option>
                    <?php foreach ($periodosDisponiveis as $pNome): ?>
                        <option value="<?= htmlspecialchars($pNome) ?>"><?= htmlspecialchars($pNome) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">Aplicar em</label>
                <select id="teAplicarEm" class="form-select form-select-sm">
                    <option value="todos">Todos (Vitrine + Portaria na hora)</option>
                    <option value="somente_reservas">Somente Reservas (Vitrine + ERP)</option>
                    <option value="somente_vitrine">Somente Reservas Online (Vitrine)</option>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">Tipo de Regra</label>
                <select id="teModo" class="form-select form-select-sm" onchange="atualizarLabelTarifa()">
                    <option value="percentual">Acréscimo Percentual (%)</option>
                    <option value="acrescimo">Acréscimo Fixo (+ R$)</option>
                    <option value="fixo">Valor Fixo Especial (R$)</option>
                </select>
            </div>
            <div class="col-12 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1" id="lblTeValor">Percentual (%)</label>
                <input type="text" id="teValor" class="form-control form-control-sm" placeholder="Ex: 50" required>
            </div>

            <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2 pt-1">
                <div class="small text-muted" id="hintTeExemplo">Ex.: 50 aumenta 50% sobre o preço normal da suíte (aceita valor negativo para promoção).</div>
                <div class="d-flex gap-2">
                    <button type="button" id="btnCancelarEdicaoTe" class="btn btn-sm btn-outline-secondary rounded-pill px-3 d-none" onclick="limparFormTarifa()">Cancelar Edição</button>
                    <button type="submit" id="btnSalvarTe" class="btn btn-sm btn-warning text-dark rounded-pill px-4 fw-bold">
                        <i class="bi bi-plus-circle-fill me-1"></i> Adicionar Tarifa Especial
                    </button>
                </div>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Evento</th>
                        <th>Janela (Início → Fim)</th>
                        <th>Aplica em</th>
                        <th>Regra de Preço</th>
                        <th>Status</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody id="tbodyTarifas"></tbody>
            </table>
        </div>
    </div>

    <!-- Bloco 3: Categorias de Suítes -->
    <div class="panel-card mb-3">
        <div class="mb-3">
            <h6 class="fw-bold mb-0"><i class="bi bi-images text-primary me-1"></i> Fotos, Descrições e Itens por Categoria</h6>
            <div class="small text-muted">Os preços e disponibilidade são puxados automaticamente do seu ERP em tempo real</div>
        </div>
        <div class="row g-3">
            <?php foreach ($categorias as $idx => $c): ?>
            <div class="col-12 col-lg-6">
                <div class="border rounded-4 p-3 bg-light h-100">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold text-primary"><?= htmlspecialchars($c['tipoquarto']) ?> <span class="badge bg-primary-subtle text-primary rounded-pill"><?= $c['qtd'] ?> suítes</span></span>
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" id="catVis_<?= $idx ?>" <?= $c['visivel'] ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="catVis_<?= $idx ?>">Visível</label>
                        </div>
                    </div>
                    <div class="row g-2">
                        <div class="col-8">
                            <label class="small text-muted fw-semibold">Título na Vitrine</label>
                            <input type="text" class="form-control form-control-sm" id="catTit_<?= $idx ?>" value="<?= htmlspecialchars($c['titulo_exibicao']) ?>">
                        </div>
                        <div class="col-4">
                            <label class="small text-muted fw-semibold">Ordem</label>
                            <input type="number" class="form-control form-control-sm" id="catOrd_<?= $idx ?>" value="<?= (int)$c['ordem'] ?>">
                        </div>
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="small text-muted fw-semibold mb-0">Galeria de Fotos (várias fotos • a 1ª é a capa)</label>
                                <label class="btn btn-xs btn-primary rounded-pill px-3 py-1 small fw-semibold mb-0" style="cursor:pointer;font-size:0.75rem;">
                                    <i class="bi bi-cloud-arrow-up me-1"></i>Enviar Fotos
                                    <input type="file" accept="image/*" multiple class="d-none" onchange="uploadFotos(<?= $idx ?>, '<?= htmlspecialchars($c['tipoquarto'], ENT_QUOTES) ?>', this)">
                                </label>
                            </div>
                            <div id="galeria_<?= $idx ?>" class="d-flex flex-wrap gap-2 p-2 bg-white border rounded-3 mb-2" style="min-height:76px;"></div>
                            <div class="input-group input-group-sm">
                                <input type="url" class="form-control" id="catFotoUrl_<?= $idx ?>" placeholder="Ou cole URL externa (https://...) e clique +">
                                <button type="button" class="btn btn-outline-secondary" onclick="adicionarFotoUrl(<?= $idx ?>, '<?= htmlspecialchars($c['tipoquarto'], ENT_QUOTES) ?>')">+</button>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="small text-muted fw-semibold">Descrição Comercial</label>
                            <textarea class="form-control form-control-sm" rows="2" id="catDesc_<?= $idx ?>"><?= htmlspecialchars($c['descricao']) ?></textarea>
                        </div>
                        <div class="col-12">
                            <label class="small text-muted fw-semibold">Itens / Comodidades (separados por vírgula)</label>
                            <input type="text" class="form-control form-control-sm" id="catCom_<?= $idx ?>" value="<?= htmlspecialchars($c['comodidades']) ?>">
                        </div>
                        <div class="col-12 text-end mt-2">
                            <button type="button" class="btn btn-sm btn-dark rounded-pill px-3 fw-semibold" onclick="salvarCategoria(<?= $idx ?>, '<?= htmlspecialchars($c['tipoquarto'], ENT_QUOTES) ?>')">
                                <i class="bi bi-save me-1"></i> Salvar Categoria
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Bloco 4: Últimas Reservas Online -->
    <div class="panel-card">
        <h6 class="fw-bold mb-3"><i class="bi bi-bookmark-check-fill text-success me-1"></i> Últimas Reservas Recebidas pela Vitrine</h6>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Código</th>
                        <th>Entrada Agendada</th>
                        <th>Categoria (Suíte)</th>
                        <th>Período</th>
                        <th>PIX / Status</th>
                        <th>Cliente / WhatsApp</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reservas)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">Nenhuma reserva recebida pela vitrine ainda.</td></tr>
                    <?php else: foreach ($reservas as $r):
                        $pixSt = $r['pix_status'] ?? 'nao_exigido';
                        $badgePix = match ($pixSt) {
                            'approved' => '<span class="badge bg-success">PIX Pago R$ ' . number_format((float)$r['valor_pix'], 2, ',', '.') . '</span>',
                            'pending' => '<span class="badge bg-warning text-dark">Aguardando PIX</span>',
                            'expired', 'cancelled' => '<span class="badge bg-secondary">Expirada</span>',
                            default => '<span class="badge bg-primary-subtle text-primary">Sem PIX</span>',
                        };
                        $entradaFmt = !empty($r['data_hora_entrada'])
                            ? date('d/m/Y H:i', strtotime($r['data_hora_entrada']))
                            : date('d/m H:i', strtotime($r['criado_em']));
                    ?>
                        <tr>
                            <td><span class="badge bg-dark font-monospace"><?= htmlspecialchars($r['codigo']) ?></span></td>
                            <td class="small fw-semibold"><?= $entradaFmt ?></td>
                            <td><?= htmlspecialchars($r['tipoquarto']) ?> <span class="badge bg-light text-dark border">Suíte <?= (int)$r['numero_quarto'] ?></span></td>
                            <td class="small">
                                <?= htmlspecialchars($r['periodo']) ?> (R$ <?= number_format((float)$r['valor_estimado'], 2, ',', '.') ?>)
                                <?php if (!empty($r['tarifa_especial'])): ?>
                                    <div><span class="badge bg-warning-subtle text-dark border border-warning-subtle" style="font-size:0.68rem;">★ <?= htmlspecialchars($r['tarifa_especial']) ?></span></div>
                                <?php endif; ?>
                            </td>
                            <td><?= $badgePix ?></td>
                            <td class="small"><?= htmlspecialchars(trim(($r['cliente_nome'] ?: 'Anônimo') . ' • ' . $r['cliente_telefone'])) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="position-fixed top-0 start-50 translate-middle-x p-3" style="z-index:1080;" id="toastZone"></div>
<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const LINK_PUBLICO = <?= json_encode($linkPublico) ?>;
const FOTOS_INICIAIS = <?= json_encode(array_map(fn($c) => ['tipo' => $c['tipoquarto'], 'fotos' => $c['fotos']], $categorias), JSON_UNESCAPED_UNICODE) ?>;
let TARIFAS_ESPECIAIS = <?= json_encode($tarifasEspeciais, JSON_UNESCAPED_UNICODE) ?>;

function escAttr(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));
}

function renderGaleria(idx, tipo, fotos) {
    const wrap = document.getElementById('galeria_' + idx);
    if (!wrap) return;
    if (!fotos || !fotos.length) {
        wrap.innerHTML = `<div class="small text-muted m-auto">Nenhuma foto enviada ainda. Clique em <strong>Enviar Fotos</strong> para selecionar várias da galeria!</div>`;
        return;
    }
    wrap.innerHTML = fotos.map((url, i) => `
        <div class="position-relative border rounded-3 overflow-hidden" style="width:92px;height:68px;background:#0f172a;">
            <img src="${escAttr(url)}" style="width:100%;height:100%;object-fit:cover;" alt="Foto ${i+1}">
            ${i === 0 ? `<span class="badge bg-primary position-absolute top-0 start-0 m-1" style="font-size:0.6rem;">CAPA</span>` : `
            <button type="button" class="btn btn-warning btn-sm p-0 px-1 position-absolute top-0 start-0 m-1" style="font-size:0.65rem;line-height:1.3;" title="Definir como capa" onclick="acaoFoto(${idx}, '${escAttr(tipo)}', 'definir_capa', '${escAttr(url)}')">★</button>`}
            <button type="button" class="btn btn-danger btn-sm p-0 px-1 position-absolute top-0 end-0 m-1" style="font-size:0.65rem;line-height:1.3;" title="Excluir foto" onclick="acaoFoto(${idx}, '${escAttr(tipo)}', 'excluir_foto', '${escAttr(url)}')">×</button>
        </div>`).join('');
}

async function uploadFotos(idx, tipo, inputEl) {
    if (!inputEl.files || !inputEl.files.length) return;
    const fd = new FormData();
    fd.append('tipoquarto', tipo);
    for (const f of inputEl.files) fd.append('fotos[]', f);
    toast(`Enviando ${inputEl.files.length} foto(s)...`);
    try {
        const resp = await fetch('api/upload_vitrine.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json());
        if (resp.ok) {
            renderGaleria(idx, tipo, resp.fotos || []);
            toast(`${resp.salvas} foto(s) comprimidas e salvas!`);
        } else {
            toast(resp.erro || 'Erro ao enviar fotos.', false);
        }
    } catch (e) {
        toast('Falha no envio das fotos.', false);
    } finally {
        inputEl.value = '';
    }
}

async function adicionarFotoUrl(idx, tipo) {
    const inp = document.getElementById('catFotoUrl_' + idx);
    const url = (inp.value || '').trim();
    if (!url) return;
    await acaoFoto(idx, tipo, 'adicionar_url', url);
    inp.value = '';
}

async function acaoFoto(idx, tipo, acao, url) {
    try {
        const resp = await fetch('api/upload_vitrine.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ acao, tipoquarto: tipo, url })
        }).then(r => r.json());
        if (resp.ok) {
            renderGaleria(idx, tipo, resp.fotos || []);
            toast(acao === 'excluir_foto' ? 'Foto removida!' : (acao === 'definir_capa' ? 'Foto definida como capa!' : 'Foto adicionada!'));
        } else {
            toast(resp.erro || 'Erro ao atualizar foto.', false);
        }
    } catch (e) {
        toast('Erro de comunicação.', false);
    }
}

FOTOS_INICIAIS.forEach((item, idx) => renderGaleria(idx, item.tipo, item.fotos));

function toast(msg, ok = true) {
    const z = document.getElementById('toastZone');
    const el = document.createElement('div');
    el.className = `alert alert-${ok ? 'dark' : 'danger'} shadow-lg border-0 rounded-pill px-4 py-2 small fw-semibold`;
    el.innerHTML = `<i class="bi bi-${ok ? 'check-circle-fill text-success' : 'exclamation-triangle-fill'} me-2"></i>${msg}`;
    z.appendChild(el);
    setTimeout(() => el.remove(), 3400);
}

function copiarTexto(txt, msg) {
    navigator.clipboard.writeText(txt).then(() => toast(msg)).catch(() => prompt('Copie:', txt));
}

function alternarCamposPix() {
    const gw = document.getElementById('pixGateway').value;
    const modo = document.getElementById('pixModo').value;
    document.getElementById('boxMercadoPago').classList.toggle('d-none', gw !== 'mercadopago');
    document.getElementById('wrapSinalValor').classList.toggle('d-none', gw === 'nenhum' || modo === 'integral');
    document.getElementById('lblSinalValor').textContent = modo === 'sinal_percentual' ? 'Percentual do Sinal (%)' : 'Valor do Sinal Fixo (R$)';
}

document.getElementById('formConfigVitrine').addEventListener('submit', async (e) => {
    e.preventDefault();
    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            acao: 'salvar_config',
            nome_exibicao: document.getElementById('cfgNome').value,
            slogan: document.getElementById('cfgSlogan').value,
            whatsapp: document.getElementById('cfgWhats').value,
            endereco: document.getElementById('cfgEnd').value,
            maps_url: document.getElementById('cfgMaps').value,
            cor_destaque: document.getElementById('cfgCor').value,
            tempo_reserva_min: document.getElementById('cfgTempo').value,
            reservas_ativas: document.getElementById('cfgAtivas').checked
        })
    }).then(r => r.json());
    toast(resp.ok ? 'Identidade da Vitrine salva!' : 'Erro ao salvar.', resp.ok);
});

document.getElementById('formPixVitrine').addEventListener('submit', async (e) => {
    e.preventDefault();
    const gw = document.getElementById('pixGateway').value;
    const secret = document.getElementById('whSecretMp').value;

    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            acao: 'salvar_pix',
            pix_gateway: gw,
            pix_modo_cobranca: document.getElementById('pixModo').value,
            pix_valor_sinal: document.getElementById('pixSinal').value,
            mp_access_token: document.getElementById('mpToken').value,
            webhook_secret: secret
        })
    }).then(r => r.json());

    if (resp.ok && resp.webhook_url) {
        document.getElementById('urlWhMp').value = resp.webhook_url;
    }
    toast(resp.ok ? 'Configuração PIX & Webhook salva!' : 'Erro ao salvar PIX.', resp.ok);
});

async function salvarCategoria(idx, tipoquarto) {
    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            acao: 'salvar_categoria',
            tipoquarto,
            titulo_exibicao: document.getElementById('catTit_' + idx).value,
            ordem: document.getElementById('catOrd_' + idx).value,
            descricao: document.getElementById('catDesc_' + idx).value,
            comodidades: document.getElementById('catCom_' + idx).value,
            visivel: document.getElementById('catVis_' + idx).checked
        })
    }).then(r => r.json());
    toast(resp.ok ? `Categoria "${tipoquarto}" atualizada!` : 'Erro ao salvar categoria.', resp.ok);
}

// ==================== DATAS ESPECIAIS & TARIFAS DE PICO ====================
function fmtDtBr(sqlDt) {
    if (!sqlDt) return '-';
    const p = sqlDt.replace('T', ' ').split(/[- :]/);
    if (p.length < 5) return sqlDt;
    return `${p[2]}/${p[1]}/${p[0]} ${p[3]}:${p[4]}`;
}

function toDatetimeLocal(sqlDt) {
    if (!sqlDt) return '';
    return sqlDt.replace(' ', 'T').slice(0, 16);
}

function fmtAjusteTe(modo, val) {
    const v = Number(val) || 0;
    const brl = Math.abs(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (modo === 'fixo') return `<span class="badge bg-primary-subtle text-primary border border-primary-subtle">Fixo R$ ${brl}</span>`;
    if (modo === 'acrescimo') return `<span class="badge bg-warning-subtle text-dark border border-warning-subtle">${v >= 0 ? '+' : '-'} R$ ${brl}</span>`;
    const pct = Number.isInteger(v) ? String(v) : v.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 2 });
    return `<span class="badge bg-danger-subtle text-danger border border-danger-subtle">${v >= 0 ? '+' : ''}${pct}%</span>`;
}

function statusBadgeTe(t) {
    if (!Number(t.ativo)) return '<span class="badge bg-secondary">Pausada</span>';
    const agora = Date.now();
    const ini = new Date(t.data_hora_inicio.replace(' ', 'T')).getTime();
    const fim = new Date(t.data_hora_fim.replace(' ', 'T')).getTime();
    if (agora >= ini && agora <= fim) return '<span class="badge bg-success">Em vigor agora</span>';
    if (agora < ini) return '<span class="badge bg-info text-dark">Agendada</span>';
    return '<span class="badge bg-light text-muted border">Encerrada</span>';
}

function renderTarifas() {
    const tb = document.getElementById('tbodyTarifas');
    if (!tb) return;
    if (!TARIFAS_ESPECIAIS || !TARIFAS_ESPECIAIS.length) {
        tb.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3 small">Nenhuma data especial cadastrada. A vitrine está usando apenas os preços normais do ERP.</td></tr>';
        return;
    }
    tb.innerHTML = TARIFAS_ESPECIAIS.map(t => {
        const escopoTipo = t.tipoquarto ? `<strong>${escAttr(t.tipoquarto)}</strong>` : 'Todas as suítes';
        const escopoPer = t.periodo ? `<strong>${escAttr(t.periodo)}</strong>` : 'Todos os períodos';
        const escopoCanal = t.aplicar_em === 'somente_vitrine'
            ? '<span class="badge bg-purple-subtle text-primary border" style="font-size:0.68rem;">Só Vitrine</span>'
            : (t.aplicar_em === 'somente_reservas'
                ? '<span class="badge bg-info-subtle text-dark border border-info-subtle" style="font-size:0.68rem;">Só Reservas</span>'
                : '<span class="badge bg-light text-muted border" style="font-size:0.68rem;">Todos (Portaria + Vitrine)</span>');
        return `
            <tr class="${Number(t.ativo) ? '' : 'opacity-50'}">
                <td class="fw-semibold small">${escAttr(t.nome)}</td>
                <td class="small font-monospace">${fmtDtBr(t.data_hora_inicio)} <span class="text-muted">→</span> ${fmtDtBr(t.data_hora_fim)}</td>
                <td class="small">${escopoTipo} • ${escopoPer}<div>${escopoCanal}</div></td>
                <td>${fmtAjusteTe(t.modo_ajuste, t.valor_ajuste)}</td>
                <td>
                    <div class="d-flex align-items-center gap-2">
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" ${Number(t.ativo) ? 'checked' : ''} onchange="alternarTarifa(${t.id}, this.checked)" title="Ativar/Pausar">
                        </div>
                        ${statusBadgeTe(t)}
                    </div>
                </td>
                <td class="text-end text-nowrap">
                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 small" onclick="editarTarifa(${t.id})" title="Editar"><i class="bi bi-pencil"></i></button>
                    <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 small" onclick="excluirTarifa(${t.id})" title="Excluir"><i class="bi bi-trash"></i></button>
                </td>
            </tr>`;
    }).join('');
}

function atualizarLabelTarifa() {
    const modo = document.getElementById('teModo').value;
    const lbl = document.getElementById('lblTeValor');
    const inp = document.getElementById('teValor');
    const hint = document.getElementById('hintTeExemplo');
    if (modo === 'fixo') {
        lbl.textContent = 'Valor Fixo Especial (R$)';
        inp.placeholder = 'Ex: 350,00';
        hint.textContent = 'Substitui o valor normal por este preço exato (recomendado quando escolher categoria/período específicos).';
    } else if (modo === 'acrescimo') {
        lbl.textContent = 'Valor do Acréscimo (R$)';
        inp.placeholder = 'Ex: 80,00';
        hint.textContent = 'Soma este valor em reais sobre o preço normal da suíte (aceita valor negativo para desconto).';
    } else {
        lbl.textContent = 'Percentual (%)';
        inp.placeholder = 'Ex: 50';
        hint.textContent = 'Ex.: 50 aumenta 50% sobre o preço normal da suíte (aceita valor negativo para promoção).';
    }
}

function editarTarifa(id) {
    const t = TARIFAS_ESPECIAIS.find(x => Number(x.id) === Number(id));
    if (!t) return;
    document.getElementById('teId').value = t.id;
    document.getElementById('teNome').value = t.nome || '';
    document.getElementById('teInicio').value = toDatetimeLocal(t.data_hora_inicio);
    document.getElementById('teFim').value = toDatetimeLocal(t.data_hora_fim);
    document.getElementById('teTipo').value = t.tipoquarto || '';
    document.getElementById('tePeriodo').value = t.periodo || '';
    document.getElementById('teAplicarEm').value = t.aplicar_em || 'todos';
    document.getElementById('teModo').value = t.modo_ajuste || 'percentual';
    document.getElementById('teValor').value = String(t.valor_ajuste).replace('.', ',');
    atualizarLabelTarifa();
    document.getElementById('btnSalvarTe').innerHTML = '<i class="bi bi-check-lg me-1"></i> Atualizar Tarifa Especial';
    document.getElementById('btnCancelarEdicaoTe').classList.remove('d-none');
    document.getElementById('formTarifaEspecial').scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function limparFormTarifa() {
    document.getElementById('teId').value = '0';
    document.getElementById('formTarifaEspecial').reset();
    atualizarLabelTarifa();
    document.getElementById('btnSalvarTe').innerHTML = '<i class="bi bi-plus-circle-fill me-1"></i> Adicionar Tarifa Especial';
    document.getElementById('btnCancelarEdicaoTe').classList.add('d-none');
}

document.getElementById('formTarifaEspecial').addEventListener('submit', async (e) => {
    e.preventDefault();
    const id = Number(document.getElementById('teId').value || 0);
    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            acao: 'salvar_tarifa_especial',
            id,
            nome: document.getElementById('teNome').value,
            data_hora_inicio: document.getElementById('teInicio').value,
            data_hora_fim: document.getElementById('teFim').value,
            tipoquarto: document.getElementById('teTipo').value,
            periodo: document.getElementById('tePeriodo').value,
            aplicar_em: document.getElementById('teAplicarEm').value,
            modo_ajuste: document.getElementById('teModo').value,
            valor_ajuste: document.getElementById('teValor').value,
            ativo: 1
        })
    }).then(r => r.json());
    if (resp.ok) {
        TARIFAS_ESPECIAIS = resp.tarifas || [];
        renderTarifas();
        limparFormTarifa();
        toast(id > 0 ? 'Tarifa especial atualizada!' : 'Data especial adicionada com sucesso!');
    } else {
        toast(resp.erro || 'Erro ao salvar data especial.', false);
    }
});

async function alternarTarifa(id, ativo) {
    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ acao: 'alternar_tarifa_especial', id, ativo })
    }).then(r => r.json());
    if (resp.ok) {
        TARIFAS_ESPECIAIS = resp.tarifas || [];
        renderTarifas();
        toast(ativo ? 'Tarifa especial ativada!' : 'Tarifa especial pausada.');
    }
}

async function excluirTarifa(id) {
    if (!confirm('Deseja excluir esta regra de data especial?')) return;
    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ acao: 'excluir_tarifa_especial', id })
    }).then(r => r.json());
    if (resp.ok) {
        TARIFAS_ESPECIAIS = resp.tarifas || [];
        renderTarifas();
        toast('Tarifa especial excluída!');
    }
}

atualizarLabelTarifa();
renderTarifas();
alternarCamposPix();
</script>
</body>
</html>
