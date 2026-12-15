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
        $gw = in_array($body['pix_gateway'] ?? '', ['nenhum', 'mercadopago', 'ton_stone'], true) ? $body['pix_gateway'] : 'nenhum';
        $modo = in_array($body['pix_modo_cobranca'] ?? '', ['integral', 'sinal_fixo', 'sinal_percentual'], true) ? $body['pix_modo_cobranca'] : 'integral';
        $sinal = (float)str_replace(',', '.', (string)($body['pix_valor_sinal'] ?? '0'));
        $mpToken = trim((string)($body['mp_access_token'] ?? ''));
        $tonProv = in_array($body['ton_provedor'] ?? '', ['pagarme_v5', 'stone_openbank'], true) ? $body['ton_provedor'] : 'pagarme_v5';
        $tonToken = trim((string)($body['ton_api_token'] ?? ''));
        $tonAcc = trim((string)($body['ton_account_id'] ?? ''));
        $tonChave = trim((string)($body['ton_chave_pix'] ?? ''));
        $secret = trim((string)($body['webhook_secret'] ?? ''));

        // Mantém tokens existentes caso o usuário deixe o campo mascarado
        $atual = vitrineCarregarConfig($conexao, $filial);
        if ($mpToken === '********') $mpToken = $atual['mp_access_token'];
        if ($tonToken === '********') $tonToken = $atual['ton_api_token'];
        if ($secret === '') $secret = $atual['webhook_secret'];

        $stmt = $conexao->prepare("
            INSERT INTO vitrine_config (id, pix_gateway, pix_modo_cobranca, pix_valor_sinal, mp_access_token, ton_provedor, ton_api_token, ton_account_id, ton_chave_pix, webhook_secret)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                pix_gateway=VALUES(pix_gateway), pix_modo_cobranca=VALUES(pix_modo_cobranca),
                pix_valor_sinal=VALUES(pix_valor_sinal), mp_access_token=VALUES(mp_access_token),
                ton_provedor=VALUES(ton_provedor), ton_api_token=VALUES(ton_api_token),
                ton_account_id=VALUES(ton_account_id), ton_chave_pix=VALUES(ton_chave_pix),
                webhook_secret=VALUES(webhook_secret)
        ");
        $stmt->bind_param("ssdssssss", $gw, $modo, $sinal, $mpToken, $tonProv, $tonToken, $tonAcc, $tonChave, $secret);
        $ok = $stmt->execute();
        $stmt->close();

        $novaUrl = vitrineUrlWebhook($filial, $gw === 'nenhum' ? 'mercadopago' : $gw, $secret);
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
$webhookTon = vitrineUrlWebhook($filial, 'ton_stone', $cfg['webhook_secret']);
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

    <!-- Bloco 2: Pagamento PIX + Webhook (Mercado Pago e Ton / Stone) -->
    <div class="panel-card mb-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-qr-code-scan text-success me-1"></i> Pagamento PIX Obrigatório &amp; Webhook das Reservas</h6>
                <div class="small text-muted">Reservas online só são confirmadas após pagamento PIX aprovado via Webhook (Mercado Pago ou Ton / Stone / Pagar.me)</div>
            </div>
        </div>

        <?php if (!vitrinePixHabilitado($cfg)): ?>
            <div class="alert alert-warning py-2 px-3 small mb-3">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>PIX ainda não configurado:</strong> nenhuma reserva online será confirmada sem pagamento. Selecione <strong>Mercado Pago</strong> ou <strong>Ton / Stone</strong> abaixo e informe as credenciais para liberar os botões de reserva com PIX na vitrine (enquanto isso, a vitrine direciona o cliente para o WhatsApp).
            </div>
        <?php endif; ?>

        <form id="formPixVitrine" class="row g-3">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold text-muted mb-1">Gateway PIX</label>
                <select id="pixGateway" class="form-select form-select-sm fw-semibold" onchange="alternarCamposPix()">
                    <option value="nenhum" <?= $cfg['pix_gateway'] === 'nenhum' ? 'selected' : '' ?>>Desativado (somente WhatsApp, sem reserva direta)</option>
                    <option value="mercadopago" <?= $cfg['pix_gateway'] === 'mercadopago' ? 'selected' : '' ?>>Mercado Pago (PIX Automático Obrigatório)</option>
                    <option value="ton_stone" <?= $cfg['pix_gateway'] === 'ton_stone' ? 'selected' : '' ?>>Ton / Stone / Pagar.me (PIX Automático Obrigatório)</option>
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

            <!-- Campos Ton / Stone / Pagar.me -->
            <div class="col-12 <?= $cfg['pix_gateway'] === 'ton_stone' ? '' : 'd-none' ?>" id="boxTonStone">
                <div class="p-3 rounded-4 bg-light border">
                    <div class="fw-bold small text-success mb-2"><i class="bi bi-bank me-1"></i>Credenciais Ton / Stone / Pagar.me</div>
                    <div class="row g-2">
                        <div class="col-12 col-md-4">
                            <label class="small text-muted fw-semibold">Tipo de Conta / API</label>
                            <select id="tonProvedor" class="form-select form-select-sm" onchange="alternarCamposPix()">
                                <option value="pagarme_v5" <?= $cfg['ton_provedor'] === 'pagarme_v5' ? 'selected' : '' ?>>Pagar.me / Stone API v5 (Chave sk_...)</option>
                                <option value="stone_openbank" <?= $cfg['ton_provedor'] === 'stone_openbank' ? 'selected' : '' ?>>Stone / Ton OpenBank PIX (Bearer + Chave PIX)</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-8">
                            <label class="small text-muted fw-semibold">Secret Key (`sk_...`) ou Bearer Token</label>
                            <input type="password" id="tonToken" class="form-control form-control-sm" placeholder="sk_live_... ou Bearer Token" value="<?= !empty($cfg['ton_api_token']) ? '********' : '' ?>">
                        </div>
                        <div class="col-12 col-md-4 ton-openbank-only <?= $cfg['ton_provedor'] === 'stone_openbank' ? '' : 'd-none' ?>">
                            <label class="small text-muted fw-semibold">Account ID (x-stone-account-id)</label>
                            <input type="text" id="tonAccountId" class="form-control form-control-sm" value="<?= htmlspecialchars($cfg['ton_account_id']) ?>">
                        </div>
                        <div class="col-12 col-md-4 ton-openbank-only <?= $cfg['ton_provedor'] === 'stone_openbank' ? '' : 'd-none' ?>">
                            <label class="small text-muted fw-semibold">Chave PIX da Conta</label>
                            <input type="text" id="tonChavePix" class="form-control form-control-sm" placeholder="CNPJ, e-mail ou chave aleatória" value="<?= htmlspecialchars($cfg['ton_chave_pix']) ?>">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="small text-muted fw-semibold">Chave Secreta do Webhook (editável)</label>
                            <input type="text" id="whSecretTon" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($cfg['webhook_secret']) ?>">
                        </div>
                        <div class="col-12">
                            <label class="small text-muted fw-semibold">URL do Webhook para cadastrar no painel Ton / Stone / Pagar.me (eventos: <code>order.paid</code> / <code>charge.paid</code>)</label>
                            <div class="input-group input-group-sm">
                                <input type="text" id="urlWhTon" class="form-control font-monospace bg-white" readonly value="<?= htmlspecialchars($webhookTon) ?>">
                                <button type="button" class="btn btn-outline-success" onclick="copiarTexto(document.getElementById('urlWhTon').value, 'URL Webhook Ton/Stone copiada!')">Copiar</button>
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
                            <td class="small"><?= htmlspecialchars($r['periodo']) ?> (R$ <?= number_format((float)$r['valor_estimado'], 2, ',', '.') ?>)</td>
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
    const tonProv = document.getElementById('tonProvedor').value;
    document.getElementById('boxMercadoPago').classList.toggle('d-none', gw !== 'mercadopago');
    document.getElementById('boxTonStone').classList.toggle('d-none', gw !== 'ton_stone');
    document.getElementById('wrapSinalValor').classList.toggle('d-none', gw === 'nenhum' || modo === 'integral');
    document.getElementById('lblSinalValor').textContent = modo === 'sinal_percentual' ? 'Percentual do Sinal (%)' : 'Valor do Sinal Fixo (R$)';
    document.querySelectorAll('.ton-openbank-only').forEach(el => el.classList.toggle('d-none', tonProv !== 'stone_openbank'));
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
    const secret = gw === 'ton_stone'
        ? document.getElementById('whSecretTon').value
        : document.getElementById('whSecretMp').value;

    const resp = await fetch('VitrineConfig.php?ajax=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            acao: 'salvar_pix',
            pix_gateway: gw,
            pix_modo_cobranca: document.getElementById('pixModo').value,
            pix_valor_sinal: document.getElementById('pixSinal').value,
            mp_access_token: document.getElementById('mpToken').value,
            ton_provedor: document.getElementById('tonProvedor').value,
            ton_api_token: document.getElementById('tonToken').value,
            ton_account_id: document.getElementById('tonAccountId').value,
            ton_chave_pix: document.getElementById('tonChavePix').value,
            webhook_secret: secret
        })
    }).then(r => r.json());

    if (resp.ok && resp.webhook_url) {
        if (gw === 'mercadopago') document.getElementById('urlWhMp').value = resp.webhook_url;
        if (gw === 'ton_stone') document.getElementById('urlWhTon').value = resp.webhook_url;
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

alternarCamposPix();
</script>
</body>
</html>
