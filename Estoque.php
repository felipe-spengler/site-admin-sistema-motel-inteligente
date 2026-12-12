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

function carregarDadosEstoque($conexao) {
    $cols = [];
    $resCols = @$conexao->query("SHOW COLUMNS FROM produtos");
    if ($resCols) {
        while ($c = $resCols->fetch_assoc()) $cols[$c['Field']] = true;
    }
    $selCodBar = isset($cols['codigo_barras']) ? "COALESCE(codigo_barras, '') AS codigo_barras" : "'' AS codigo_barras";
    $selCusto  = isset($cols['preco_custo']) ? "COALESCE(preco_custo, 0) AS preco_custo" : "0 AS preco_custo";
    $selMin    = isset($cols['estoque_minimo']) ? "COALESCE(estoque_minimo, 0) AS estoque_minimo" : "0 AS estoque_minimo";
    $selCat    = isset($cols['categoria']) ? "COALESCE(NULLIF(TRIM(categoria), ''), 'Diversos') AS categoria" : "'Diversos' AS categoria";

    $sql = "SELECT idproduto, descricao, valorproduto, estoque, ultimacompra, $selCat, $selCodBar, $selCusto, $selMin
            FROM produtos ORDER BY descricao ASC";
    $produtos = [];
    $totalItens = 0;
    $controlados = 0;
    $estoqueBaixo = 0;
    $zerados = 0;
    $valorEstoqueVenda = 0.0;
    $valorEstoqueCusto = 0.0;

    $res = $conexao->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $estRaw = trim((string)($r['estoque'] ?? '-'));
            $controlado = ($estRaw !== '' && $estRaw !== '-' && is_numeric($estRaw));
            $estNum = $controlado ? (int)$estRaw : null;
            $min = (int)$r['estoque_minimo'];
            $venda = (float)$r['valorproduto'];
            $custo = (float)$r['preco_custo'];
            $margem = ($custo > 0 && $venda > 0) ? round((($venda - $custo) / $venda) * 100, 1) : null;

            $status = 'nao_controlado';
            if ($controlado) {
                $controlados++;
                $valorEstoqueVenda += max(0, $estNum) * $venda;
                $valorEstoqueCusto += max(0, $estNum) * $custo;
                if ($estNum <= 0) {
                    $status = 'zerado';
                    $zerados++;
                    $estoqueBaixo++;
                } elseif ($min > 0 && $estNum <= $min) {
                    $status = 'baixo';
                    $estoqueBaixo++;
                } else {
                    $status = 'ok';
                }
            }

            $totalItens++;
            $produtos[] = [
                'id' => (int)$r['idproduto'],
                'descricao' => $r['descricao'],
                'categoria' => $r['categoria'],
                'codigo_barras' => $r['codigo_barras'],
                'venda' => round($venda, 2),
                'custo' => round($custo, 2),
                'margem' => $margem,
                'estoque_raw' => $estRaw,
                'estoque_num' => $estNum,
                'estoque_minimo' => $min,
                'status' => $status,
                'sugestao_compra' => ($controlado && ($status === 'zerado' || $status === 'baixo'))
                    ? max(1, ($min > 0 ? ($min * 2) : 10) - max(0, $estNum))
                    : 0,
                'ultima_compra' => !empty($r['ultimacompra']) ? date('d/m/Y', strtotime($r['ultimacompra'])) : '—'
            ];
        }
    }

    // Últimas movimentações de estoque (se a tabela já existir)
    $movimentacoes = [];
    $chkMov = @$conexao->query("SHOW TABLES LIKE 'estoque_movimentacoes'");
    if ($chkMov && $chkMov->num_rows > 0) {
        $resMov = @$conexao->query("
            SELECT id, data_hora, idproduto, descricao_produto, tipo, quantidade, estoque_anterior, estoque_novo, custo_unitario, fornecedor, observacao, usuario
            FROM estoque_movimentacoes
            ORDER BY data_hora DESC
            LIMIT 100
        ");
        if ($resMov) {
            while ($m = $resMov->fetch_assoc()) {
                $movimentacoes[] = [
                    'data_fmt' => $m['data_hora'] ? date('d/m/Y H:i', strtotime($m['data_hora'])) : '—',
                    'idproduto' => (int)$m['idproduto'],
                    'descricao' => $m['descricao_produto'] ?: ('Produto #' . $m['idproduto']),
                    'tipo' => $m['tipo'],
                    'quantidade' => (int)$m['quantidade'],
                    'estoque_anterior' => $m['estoque_anterior'],
                    'estoque_novo' => $m['estoque_novo'],
                    'custo_unitario' => round((float)$m['custo_unitario'], 2),
                    'fornecedor' => $m['fornecedor'] ?: '',
                    'observacao' => $m['observacao'] ?: '',
                    'usuario' => $m['usuario'] ?: 'sistema'
                ];
            }
        }
    }

    return [
        'atualizado_em' => date('H:i:s'),
        'resumo' => [
            'total_produtos' => $totalItens,
            'controlados' => $controlados,
            'estoque_baixo' => $estoqueBaixo,
            'zerados' => $zerados,
            'valor_venda' => round($valorEstoqueVenda, 2),
            'valor_custo' => round($valorEstoqueCusto, 2)
        ],
        'produtos' => $produtos,
        'movimentacoes' => $movimentacoes
    ];
}

$payload = carregarDadosEstoque($conexao);
$conexao->close();

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Estoque &amp; Compras - <?= htmlspecialchars(ucfirst($filial)) ?></title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --bg-page: #f4f7fb; --card-border: #e2e8f0; }
        body { font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; background: var(--bg-page); color: #0f172a; }
        .main-container { max-width: 1180px; margin: 0 auto; }
        .hero-box {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff; border-radius: 18px; padding: 20px 24px;
            box-shadow: 0 14px 32px -14px rgba(15, 23, 42, 0.42);
        }
        .hero-tile {
            background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.08);
            border-radius: 14px; padding: 13px 15px; height: 100%;
        }
        .hero-tile-label { font-size: 0.69rem; text-transform: uppercase; letter-spacing: 0.6px; color: #94a3b8; font-weight: 700; }
        .hero-tile-val { font-size: 1.32rem; font-weight: 800; margin-top: 3px; line-height: 1.2; }
        .panel-card, .tabs-wrap {
            background: #fff; border: 1px solid var(--card-border); border-radius: 16px;
            box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.12);
        }
        .tabs-wrap { padding: 6px; }
        .tabs-wrap .nav-link { border-radius: 11px; font-weight: 700; font-size: 0.86rem; color: #64748b; padding: 9px 12px; }
        .tabs-wrap .nav-link.active { background: linear-gradient(135deg, #2563eb, #1d4ed8); color: #fff; }
        .table-modern th {
            font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.45px;
            color: #64748b; background: #f8fafc; border-bottom: 1px solid #e2e8f0;
            padding: 10px 12px; white-space: nowrap;
        }
        .table-modern td { font-size: 0.85rem; padding: 9px 12px; vertical-align: middle; border-color: #f1f5f9; }
        .st-pill { font-size: 0.7rem; font-weight: 800; padding: 3px 8px; border-radius: 999px; }
        .st-zerado { background: #fee2e2; color: #b91c1c; }
        .st-baixo { background: #fef3c7; color: #b45309; }
        .st-ok { background: #dcfce7; color: #15803d; }
        .st-nao_controlado { background: #f1f5f9; color: #64748b; }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:38px;height:38px;background:rgba(16,185,129,0.22);color:#34d399;">
                    <i class="bi bi-boxes fs-5"></i>
                </div>
                <div>
                    <h5 class="mb-0 fw-bold">Estoque &amp; Lista de Compras</h5>
                    <div class="small text-white-50">
                        Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong>
                        <span class="mx-1">•</span>
                        Atualizado às <strong class="text-white" id="lblAtualizado"><?= htmlspecialchars($payload['atualizado_em']) ?></strong>
                    </div>
                </div>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-success rounded-pill px-3 fw-semibold" onclick="copiarListaCompras()">
                    <i class="bi bi-whatsapp me-1"></i> Copiar Lista de Compras
                </button>
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnAtualizar" onclick="recarregar()">
                    <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
                </button>
            </div>
        </div>

        <div class="row g-2 g-md-3">
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Itens em Alerta / Zerados</div>
                    <div class="hero-tile-val text-danger" id="kpiBaixo">0</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Produtos Controlados</div>
                    <div class="hero-tile-val text-info" id="kpiControlados">0</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Valor em Estoque (Venda)</div>
                    <div class="hero-tile-val text-success" id="kpiValVenda">R$ 0,00</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Valor em Estoque (Custo)</div>
                    <div class="hero-tile-val text-white" id="kpiValCusto">R$ 0,00</div>
                </div>
            </div>
        </div>
    </div>

    <div class="tabs-wrap mb-3">
        <ul class="nav nav-pills nav-fill gap-1" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-compras" type="button" role="tab">
                    <i class="bi bi-cart-check-fill me-1"></i>Lista de Compras <span class="badge bg-danger ms-1" id="badgeCompras">0</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-catalogo" type="button" role="tab">
                    <i class="bi bi-box-seam me-1"></i>Todo o Estoque
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-mov" type="button" role="tab">
                    <i class="bi bi-clock-history me-1"></i>Movimentações
                </button>
            </li>
        </ul>
    </div>

    <div class="tab-content">
        <!-- Aba 1: Lista de Compras -->
        <div class="tab-pane fade show active" id="tab-compras" role="tabpanel">
            <div class="panel-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table table-hover table-modern mb-0">
                        <thead>
                            <tr>
                                <th>Produto</th>
                                <th>Categoria</th>
                                <th class="text-center">Atual</th>
                                <th class="text-center">Mínimo</th>
                                <th class="text-center">Sugestão Compra</th>
                                <th class="text-end">Últ. Custo</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyCompras"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Aba 2: Todo o Estoque -->
        <div class="tab-pane fade" id="tab-catalogo" role="tabpanel">
            <div class="panel-card p-3 mb-3">
                <div class="row g-2">
                    <div class="col-12 col-md-7">
                        <input type="text" id="buscaProd" class="form-control form-control-sm" placeholder="Buscar por nome, categoria, ID ou código de barras..." oninput="renderizarCatalogo()">
                    </div>
                    <div class="col-12 col-md-5">
                        <select id="filtroSt" class="form-select form-select-sm" onchange="renderizarCatalogo()">
                            <option value="">Todos os status</option>
                            <option value="zerado">Zerado</option>
                            <option value="baixo">Estoque Baixo</option>
                            <option value="ok">Estoque OK</option>
                            <option value="nao_controlado">Sem controle de estoque</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="panel-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table table-hover table-modern mb-0">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Produto</th>
                                <th>Cód. Barras</th>
                                <th class="text-end">Venda</th>
                                <th class="text-end">Custo / Margem</th>
                                <th class="text-center">Estoque</th>
                                <th class="text-center">Mínimo</th>
                                <th>Últ. Compra</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyCatalogo"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Aba 3: Movimentações -->
        <div class="tab-pane fade" id="tab-mov" role="tabpanel">
            <div class="panel-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table table-hover table-modern mb-0">
                        <thead>
                            <tr>
                                <th>Data/Hora</th>
                                <th>Tipo</th>
                                <th>Produto</th>
                                <th class="text-center">Qtd</th>
                                <th class="text-center">Saldo</th>
                                <th class="text-end">Custo Un.</th>
                                <th>Fornecedor / Obs</th>
                                <th>Operador</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyMov"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<div class="position-fixed top-0 start-50 translate-middle-x p-3" style="z-index:1080;" id="toastZone"></div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="application/json" id="estoque-json-data"><?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?></script>
<script>
let dados = JSON.parse(document.getElementById('estoque-json-data').textContent);
const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));

function toast(msg) {
    const z = document.getElementById('toastZone');
    const el = document.createElement('div');
    el.className = 'alert alert-dark shadow-lg border-0 rounded-pill px-4 py-2 small fw-semibold';
    el.innerHTML = `<i class="bi bi-check-circle-fill text-success me-2"></i>${esc(msg)}`;
    z.appendChild(el);
    setTimeout(() => el.remove(), 3000);
}

function renderizarTudo() {
    const r = dados.resumo || {};
    document.getElementById('lblAtualizado').textContent = dados.atualizado_em || '--';
    document.getElementById('kpiBaixo').textContent = `${r.estoque_baixo || 0} (${r.zerados || 0} zer.)`;
    document.getElementById('kpiControlados').textContent = `${r.controlados || 0} / ${r.total_produtos || 0}`;
    document.getElementById('kpiValVenda').textContent = fmtBRL(r.valor_venda);
    document.getElementById('kpiValCusto').textContent = fmtBRL(r.valor_custo);

    const compras = (dados.produtos || []).filter(p => p.status === 'zerado' || p.status === 'baixo');
    document.getElementById('badgeCompras').textContent = compras.length;

    const tbC = document.getElementById('tbodyCompras');
    if (!compras.length) {
        tbC.innerHTML = `<tr><td colspan="7" class="text-center text-success py-4 fw-semibold"><i class="bi bi-check-circle-fill me-2"></i>Nenhum produto abaixo do estoque mínimo!</td></tr>`;
    } else {
        tbC.innerHTML = compras.map(p => `
            <tr>
                <td class="fw-bold">${esc(p.descricao)}</td>
                <td><span class="badge bg-light text-secondary border">${esc(p.categoria)}</span></td>
                <td class="text-center fw-bold text-danger">${p.estoque_num}</td>
                <td class="text-center text-muted">${p.estoque_minimo}</td>
                <td class="text-center"><span class="badge bg-primary rounded-pill px-3">+${p.sugestao_compra} un.</span></td>
                <td class="text-end">${p.custo > 0 ? fmtBRL(p.custo) : '—'}</td>
                <td><span class="st-pill st-${p.status}">${p.status === 'zerado' ? 'ZERADO' : 'BAIXO'}</span></td>
            </tr>`).join('');
    }

    renderizarCatalogo();

    const movs = dados.movimentacoes || [];
    const tbM = document.getElementById('tbodyMov');
    if (!movs.length) {
        tbM.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">Nenhuma movimentação registrada ainda.</td></tr>`;
    } else {
        tbM.innerHTML = movs.map(m => {
            const isEntrada = m.tipo === 'ENTRADA_COMPRA';
            const badge = isEntrada
                ? `<span class="badge bg-success-subtle text-success border border-success-subtle">Entrada</span>`
                : `<span class="badge bg-secondary-subtle text-secondary border">Saída</span>`;
            const obsTxt = [m.fornecedor, m.observacao].filter(Boolean).join(' • ') || '—';
            return `
                <tr>
                    <td class="text-nowrap text-muted">${esc(m.data_fmt)}</td>
                    <td>${badge}</td>
                    <td class="fw-medium">${esc(m.descricao)}</td>
                    <td class="text-center fw-bold ${isEntrada ? 'text-success' : 'text-danger'}">${isEntrada ? '+' : '-'}${m.quantidade}</td>
                    <td class="text-center text-nowrap">${m.estoque_anterior ?? '—'} → <strong>${m.estoque_novo ?? '—'}</strong></td>
                    <td class="text-end">${m.custo_unitario > 0 ? fmtBRL(m.custo_unitario) : '—'}</td>
                    <td class="small text-muted">${esc(obsTxt)}</td>
                    <td><span class="badge bg-light text-dark border">${esc(m.usuario)}</span></td>
                </tr>`;
        }).join('');
    }
}

function renderizarCatalogo() {
    const q = (document.getElementById('buscaProd').value || '').toLowerCase().trim();
    const st = document.getElementById('filtroSt').value;
    const lista = (dados.produtos || []).filter(p => {
        if (st && p.status !== st) return false;
        if (q) {
            const hay = `${p.id} ${p.descricao} ${p.categoria} ${p.codigo_barras}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
    const tb = document.getElementById('tbodyCatalogo');
    if (!lista.length) {
        tb.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">Nenhum produto encontrado.</td></tr>`;
        return;
    }
    tb.innerHTML = lista.map(p => `
        <tr>
            <td class="text-muted">#${p.id}</td>
            <td>
                <div class="fw-semibold">${esc(p.descricao)}</div>
                <div class="small text-muted" style="font-size:0.72rem;">${esc(p.categoria)}</div>
            </td>
            <td class="text-muted small font-monospace">${esc(p.codigo_barras || '—')}</td>
            <td class="text-end fw-bold text-primary text-nowrap">${fmtBRL(p.venda)}</td>
            <td class="text-end text-nowrap">
                <div>${p.custo > 0 ? fmtBRL(p.custo) : '—'}</div>
                ${p.margem !== null ? `<div class="small text-success" style="font-size:0.7rem;">${p.margem}% margem</div>` : ''}
            </td>
            <td class="text-center"><span class="st-pill st-${p.status}">${esc(p.estoque_raw)}</span></td>
            <td class="text-center text-muted">${p.estoque_minimo || '—'}</td>
            <td class="text-nowrap text-muted small">${esc(p.ultima_compra)}</td>
        </tr>`).join('');
}

function copiarListaCompras() {
    const compras = (dados.produtos || []).filter(p => p.status === 'zerado' || p.status === 'baixo');
    if (!compras.length) {
        toast('Nenhum item com estoque baixo para comprar!');
        return;
    }
    const linhas = [
        `*LISTA DE COMPRAS - MOTEL <?= strtoupper(htmlspecialchars($filial)) ?>*`,
        ...compras.map(p => `• ${p.descricao}: comprar ${p.sugestao_compra} un. (atual: ${p.estoque_num}, mín: ${p.estoque_minimo})`)
    ];
    navigator.clipboard.writeText(linhas.join('\n'))
        .then(() => toast('Lista de compras copiada! Cole no WhatsApp.'))
        .catch(() => toast('Não foi possível copiar automaticamente.'));
}

async function recarregar() {
    const btn = document.getElementById('btnAtualizar');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...'; }
    try {
        dados = await fetch('Estoque.php?ajax=1', { credentials: 'same-origin' }).then(r => r.json());
        renderizarTudo();
    } finally {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Atualizar'; }
    }
}

renderizarTudo();
</script>
</body>
</html>
