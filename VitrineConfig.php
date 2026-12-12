<?php
date_default_timezone_set('America/Sao_Paulo');
include 'verificar_acesso.php';

if (!isset($_COOKIE["usuario_filial"])) {
    header("Location: index.php");
    exit();
}

$filial = $_COOKIE["usuario_filial"];
switch ($filial) {
    case "abelardo": include 'conexaoAbelardo.php'; break;
    case "toledo": include 'conexao2.php'; break;
    case "xanxere": include 'conexaoXanxere.php'; break;
    case "venus": include 'conexaoVenus.php'; break;
    default: die("Filial inválida.");
}

$conexao = conectarAoBanco();
verificarCookie($conexao, basename($_SERVER['PHP_SELF']));
verificarCargoUsuario(['admin']);

// Garante tabelas da Vitrine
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
        status VARCHAR(20) DEFAULT 'ativa'
    ) ENGINE=InnoDB
");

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

    if ($acao === 'salvar_categoria') {
        $tipo = trim((string)($body['tipoquarto'] ?? ''));
        $titulo = trim((string)($body['titulo_exibicao'] ?? ''));
        $desc = trim((string)($body['descricao'] ?? ''));
        $comod = trim((string)($body['comodidades'] ?? ''));
        $foto = trim((string)($body['foto_url'] ?? ''));
        $fotosJson = $foto !== '' ? json_encode([$foto], JSON_UNESCAPED_SLASHES) : json_encode([]);
        $ordem = (int)($body['ordem'] ?? 0);
        $visivel = !empty($body['visivel']) ? 1 : 0;

        $stmt = $conexao->prepare("
            INSERT INTO vitrine_categorias (tipoquarto, titulo_exibicao, descricao, comodidades, fotos_json, ordem, visivel)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                titulo_exibicao=VALUES(titulo_exibicao), descricao=VALUES(descricao),
                comodidades=VALUES(comodidades), fotos_json=VALUES(fotos_json),
                ordem=VALUES(ordem), visivel=VALUES(visivel)
        ");
        $stmt->bind_param("sssssii", $tipo, $titulo, $desc, $comod, $fotosJson, $ordem, $visivel);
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

// Carrega configuração atual
$cfg = [
    'nome_exibicao' => 'Motel ' . ucfirst($filial),
    'slogan' => 'Conforto, discrição e privacidade 24 horas',
    'whatsapp' => '', 'endereco' => '', 'maps_url' => '',
    'cor_destaque' => '#e11d48', 'tempo_reserva_min' => 30, 'reservas_ativas' => 1
];
$resCfg = @$conexao->query("SELECT * FROM vitrine_config WHERE id = 1 LIMIT 1");
if ($resCfg && $rowCfg = $resCfg->fetch_assoc()) {
    $cfg = array_merge($cfg, $rowCfg);
}

// Categorias existentes na tabela quartos + dados da vitrine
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
        $foto = '';
        if ($m && !empty($m['fotos_json'])) {
            $arr = json_decode($m['fotos_json'], true);
            if (is_array($arr) && !empty($arr[0])) $foto = $arr[0];
        }
        $categorias[] = [
            'tipoquarto' => $tipo,
            'qtd' => (int)$t['qtd'],
            'titulo_exibicao' => ($m && !empty($m['titulo_exibicao'])) ? $m['titulo_exibicao'] : ('Suíte ' . ucfirst($tipo)),
            'descricao' => ($m && !empty($m['descricao'])) ? $m['descricao'] : '',
            'comodidades' => ($m && !empty($m['comodidades'])) ? $m['comodidades'] : 'Garagem Privativa, Ar-Condicionado, Wi-Fi Grátis, Smart TV',
            'foto_url' => $foto,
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
                    <div class="small text-white-50">Página pública de vendas do motel (sem comissão!) • Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong></div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" onclick="copiarLink()">
                    <i class="bi bi-link-45deg me-1"></i> Copiar Link Público
                </button>
                <a href="vitrine.php?filial=<?= urlencode($filial) ?>" target="_blank" class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold">
                    <i class="bi bi-box-arrow-up-right me-1"></i> Abrir Vitrine
                </a>
            </div>
        </div>
    </div>

    <!-- Identidade e Configurações da Vitrine -->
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
                    <i class="bi bi-check-lg me-1"></i> Salvar Vitrine
                </button>
            </div>
        </form>
    </div>

    <!-- Categorias de Suítes -->
    <div class="panel-card mb-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-images text-primary me-1"></i> Fotos, Descrições e Itens por Categoria</h6>
                <div class="small text-muted">Os preços e disponibilidade são puxados automaticamente do seu ERP em tempo real</div>
            </div>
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
                            <label class="small text-muted fw-semibold">URL da Foto de Capa</label>
                            <input type="url" class="form-control form-control-sm" id="catFoto_<?= $idx ?>" placeholder="https://..." value="<?= htmlspecialchars($c['foto_url']) ?>">
                        </div>
                        <div class="col-12">
                            <label class="small text-muted fw-semibold">Descrição Comercial</label>
                            <textarea class="form-control form-control-sm" rows="2" id="catDesc_<?= $idx ?>" placeholder="Ex: Suíte luxuosa com hidromassagem, iluminação LED e garagem privativa..."><?= htmlspecialchars($c['descricao']) ?></textarea>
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

    <!-- Últimas Reservas Online -->
    <div class="panel-card">
        <h6 class="fw-bold mb-3"><i class="bi bi-bookmark-check-fill text-success me-1"></i> Últimas Reservas Recebidas pela Vitrine</h6>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Código</th>
                        <th>Data/Hora</th>
                        <th>Categoria (Suíte)</th>
                        <th>Período</th>
                        <th>Cliente / WhatsApp</th>
                        <th>Expira</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reservas)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">Nenhuma reserva recebida pela vitrine ainda.</td></tr>
                    <?php else: foreach ($reservas as $r): ?>
                        <tr>
                            <td><span class="badge bg-success-subtle text-success font-monospace"><?= htmlspecialchars($r['codigo']) ?></span></td>
                            <td class="small text-muted"><?= date('d/m H:i', strtotime($r['criado_em'])) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($r['tipoquarto']) ?> <span class="badge bg-light text-dark border">Suíte <?= (int)$r['numero_quarto'] ?></span></td>
                            <td class="small"><?= htmlspecialchars($r['periodo']) ?> (R$ <?= number_format((float)$r['valor_estimado'], 2, ',', '.') ?>)</td>
                            <td class="small"><?= htmlspecialchars(trim(($r['cliente_nome'] ?: 'Anônimo') . ' • ' . $r['cliente_telefone'])) ?></td>
                            <td class="small text-muted"><?= date('H:i', strtotime($r['expira_em'])) ?></td>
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

function toast(msg, ok = true) {
    const z = document.getElementById('toastZone');
    const el = document.createElement('div');
    el.className = `alert alert-${ok ? 'dark' : 'danger'} shadow-lg border-0 rounded-pill px-4 py-2 small fw-semibold`;
    el.innerHTML = `<i class="bi bi-${ok ? 'check-circle-fill text-success' : 'exclamation-triangle-fill'} me-2"></i>${msg}`;
    z.appendChild(el);
    setTimeout(() => el.remove(), 3200);
}

function copiarLink() {
    navigator.clipboard.writeText(LINK_PUBLICO)
        .then(() => toast('Link público copiado! Coloque na bio do Instagram e Google Maps.'))
        .catch(() => prompt('Copie o link:', LINK_PUBLICO));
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
    toast(resp.ok ? 'Configurações da Vitrine salvas!' : 'Erro ao salvar.', resp.ok);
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
            foto_url: document.getElementById('catFoto_' + idx).value,
            descricao: document.getElementById('catDesc_' + idx).value,
            comodidades: document.getElementById('catCom_' + idx).value,
            visivel: document.getElementById('catVis_' + idx).checked
        })
    }).then(r => r.json());
    toast(resp.ok ? `Categoria "${tipoquarto}" atualizada na vitrine!` : 'Erro ao salvar categoria.', resp.ok);
}
</script>
</body>
</html>
