<?php
date_default_timezone_set('America/Sao_Paulo');

include 'verificar_acesso.php';

if (!isset($_COOKIE["usuario_filial"])) {
    header("Location: index.php");
    exit();
}
if (!isset($_COOKIE["usuario_nome"])) {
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

function carregarResumoCaixaAtual($conexao) {
    $dados = [
        'aberto' => false,
        'operador' => 'N/A',
        'hora_abre' => '--',
        'saldo_abre' => 0.0,
        'totais' => [
            'quartos' => 0.0,
            'consumo_suites' => 0.0,
            'vendas_avulsas' => 0.0,
            'consumo_total' => 0.0,
            'descontos' => 0.0,
            'acrescimos' => 0.0,
            'total_caixa' => 0.0,
            'qtd_locacoes' => 0,
            'dinheiro' => 0.0,
            'pix' => 0.0,
            'cartao' => 0.0,
            'itens_vendidos' => 0,
            'valor_vendido' => 0.0
        ],
        'locacoes' => [],
        'produtos' => [],
        'atualizado_em' => date('H:i:s')
    ];

    $resCaixa = $conexao->query("SELECT id, usuarioabre, horaabre, saldoabre FROM caixa WHERE horafecha IS NULL ORDER BY id DESC LIMIT 1");
    if (!$resCaixa || $resCaixa->num_rows === 0) {
        return $dados;
    }

    $rowCaixa = $resCaixa->fetch_assoc();
    $resCaixa->close();

    $idCaixa = (int)$rowCaixa['id'];
    $dados['aberto'] = true;
    $dados['operador'] = $rowCaixa['usuarioabre'] ?: 'N/A';
    $dados['hora_abre'] = !empty($rowCaixa['horaabre']) ? date('d/m/Y H:i', strtotime($rowCaixa['horaabre'])) : '--';
    $dados['saldo_abre'] = (float)($rowCaixa['saldoabre'] ?? 0);

    // 1. Locações + justificativas + pagamentos
    $sqlLoc = "
        SELECT 
            rl.idlocacao,
            rl.horainicio,
            rl.horafim,
            rl.numquarto,
            rl.valorquarto,
            rl.valorconsumo,
            rl.pagodinheiro,
            rl.pagopix,
            rl.pagocartao,
            COALESCE(SUM(CASE WHEN j.tipo = 'acrescimo' THEN j.valor ELSE 0 END), 0) AS total_acrescimo,
            COALESCE(SUM(CASE WHEN j.tipo = 'desconto' THEN j.valor ELSE 0 END), 0) AS total_desconto
        FROM registralocado rl
        LEFT JOIN justificativa j ON rl.idlocacao = j.idlocacao
        WHERE rl.idcaixaatual = ?
        GROUP BY rl.idlocacao, rl.horainicio, rl.horafim, rl.numquarto, rl.valorquarto, rl.valorconsumo, rl.pagodinheiro, rl.pagopix, rl.pagocartao
        ORDER BY rl.horainicio DESC
    ";
    $stmt = $conexao->prepare($sqlLoc);
    if ($stmt) {
        $stmt->bind_param("i", $idCaixa);
        $stmt->execute();
        $resLoc = $stmt->get_result();
        while ($row = $resLoc->fetch_assoc()) {
            $vq = (float)$row['valorquarto'];
            $vc = (float)$row['valorconsumo'];
            $ac = (float)$row['total_acrescimo'];
            $dc = (float)$row['total_desconto'];
            $tot = $vq + $vc + $ac - $dc;

            $dados['totais']['quartos'] += $vq;
            $dados['totais']['consumo_suites'] += $vc;
            $dados['totais']['acrescimos'] += $ac;
            $dados['totais']['descontos'] += $dc;
            $dados['totais']['dinheiro'] += (float)($row['pagodinheiro'] ?? 0);
            $dados['totais']['pix'] += (float)($row['pagopix'] ?? 0);
            $dados['totais']['cartao'] += (float)($row['pagocartao'] ?? 0);
            $dados['totais']['qtd_locacoes']++;

            $dados['locacoes'][] = [
                'tipo' => 'locacao',
                'inicio' => $row['horainicio'] ? date('d/m H:i', strtotime($row['horainicio'])) : '—',
                'fim' => $row['horafim'] ? date('d/m H:i', strtotime($row['horafim'])) : '—',
                'quarto' => 'Suíte ' . $row['numquarto'],
                'valor_quarto' => round($vq, 2),
                'valor_consumo' => round($vc, 2),
                'desconto' => round($dc, 2),
                'acrescimo' => round($ac, 2),
                'total' => round($tot, 2)
            ];
        }
        $stmt->close();
    }

    // 2. Vendas Avulsas (excluindo adiantamentos)
    $stmtAv = @$conexao->prepare("SELECT horario, descricao, quantidade, valorunidade, valortotal, formapagamento, tipo FROM vendas_avulsas WHERE idcaixa = ? AND COALESCE(tipo, '') != 'adiantamento' ORDER BY horario DESC");
    $produtosAvulsos = [];
    if ($stmtAv) {
        $stmtAv->bind_param("i", $idCaixa);
        $stmtAv->execute();
        $resAv = $stmtAv->get_result();
        while ($rowAv = $resAv->fetch_assoc()) {
            $val = (float)$rowAv['valortotal'];
            $pgto = strtolower(trim($rowAv['formapagamento'] ?? ''));
            $dados['totais']['vendas_avulsas'] += $val;
            if ($pgto === 'dinheiro') $dados['totais']['dinheiro'] += $val;
            elseif ($pgto === 'pix') $dados['totais']['pix'] += $val;
            elseif ($pgto !== '') $dados['totais']['cartao'] += $val;

            $tipoTag = ($rowAv['tipo'] === 'funcionario') ? ' (Func)' : '';
            $pgtoTag = $pgto ? ' [' . strtoupper($pgto) . ']' : '';
            $dados['locacoes'][] = [
                'tipo' => 'avulsa',
                'inicio' => !empty($rowAv['horario']) ? date('d/m H:i', strtotime($rowAv['horario'])) : '—',
                'fim' => 'Avulsa',
                'quarto' => $rowAv['descricao'] . $tipoTag . $pgtoTag,
                'valor_quarto' => 0.0,
                'valor_consumo' => round($val, 2),
                'desconto' => 0.0,
                'acrescimo' => 0.0,
                'total' => round($val, 2)
            ];

            $qtd = (int)$rowAv['quantidade'];
            $desc = trim($rowAv['descricao'] ?: 'Venda Avulsa');
            if ($qtd > 0) {
                $unit = (float)($rowAv['valorunidade'] ?: ($val / $qtd));
                $key = $desc . '|' . number_format($unit, 2, '.', '');
                if (!isset($produtosAvulsos[$key])) {
                    $produtosAvulsos[$key] = ['descricao' => $desc . ' (Avulsa)', 'quantidade' => 0, 'valor_unit' => $unit, 'valor_total' => 0.0];
                }
                $produtosAvulsos[$key]['quantidade'] += $qtd;
                $produtosAvulsos[$key]['valor_total'] += $val;
            }
        }
        $stmtAv->close();
    }

    // 3. Produtos vendidos nas suítes (1 única query com JOIN)
    $sqlProd = "
        SELECT 
            COALESCE(p.descricao, CONCAT('Produto #', rv.idproduto)) AS descricao,
            SUM(rv.quantidade) AS qtd_total,
            rv.valorunidade,
            SUM(rv.quantidade * rv.valorunidade) AS val_total
        FROM registravendido rv
        LEFT JOIN produtos p ON p.idproduto = rv.idproduto
        WHERE rv.idcaixaatual = ?
        GROUP BY rv.idproduto, p.descricao, rv.valorunidade
        ORDER BY val_total DESC, descricao ASC
    ";
    $stmtProd = $conexao->prepare($sqlProd);
    if ($stmtProd) {
        $stmtProd->bind_param("i", $idCaixa);
        $stmtProd->execute();
        $resProd = $stmtProd->get_result();
        while ($rp = $resProd->fetch_assoc()) {
            $qtd = (int)$rp['qtd_total'];
            $unit = (float)$rp['valorunidade'];
            $tot = (float)$rp['val_total'];
            $dados['produtos'][] = [
                'descricao' => $rp['descricao'],
                'quantidade' => $qtd,
                'valor_unit' => round($unit, 2),
                'valor_total' => round($tot, 2)
            ];
            $dados['totais']['itens_vendidos'] += $qtd;
            $dados['totais']['valor_vendido'] += $tot;
        }
        $stmtProd->close();
    }

    foreach ($produtosAvulsos as $pa) {
        $dados['produtos'][] = [
            'descricao' => $pa['descricao'],
            'quantidade' => $pa['quantidade'],
            'valor_unit' => round($pa['valor_unit'], 2),
            'valor_total' => round($pa['valor_total'], 2)
        ];
        $dados['totais']['itens_vendidos'] += $pa['quantidade'];
        $dados['totais']['valor_vendido'] += $pa['valor_total'];
    }

    $dados['totais']['consumo_total'] = round($dados['totais']['consumo_suites'] + $dados['totais']['vendas_avulsas'], 2);
    $dados['totais']['total_caixa'] = round(
        $dados['totais']['quartos'] + $dados['totais']['consumo_total'] + $dados['totais']['acrescimos'] - $dados['totais']['descontos'],
        2
    );

    return $dados;
}

$conexao = conectarAoBanco();
$dados = carregarResumoCaixaAtual($conexao);
$conexao->close();

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Caixa Atual - <?= htmlspecialchars(ucfirst($filial)) ?></title>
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
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            padding: 13px 15px;
            height: 100%;
        }
        .hero-tile-label {
            font-size: 0.69rem;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #94a3b8;
            font-weight: 700;
        }
        .hero-tile-val {
            font-size: 1.35rem;
            font-weight: 800;
            margin-top: 3px;
            line-height: 1.2;
        }
        .pay-chip-dark {
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 10px;
            padding: 6px 11px;
            font-size: 0.78rem;
            color: #e2e8f0;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .tabs-wrap {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 6px;
            box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.12);
        }
        .tabs-wrap .nav-link {
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.88rem;
            color: var(--text-muted);
            padding: 9px 14px;
            transition: all 0.15s ease;
        }
        .tabs-wrap .nav-link.active {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: #fff;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
        }
        .table-card {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 22px -14px rgba(15, 23, 42, 0.14);
        }
        .table-modern th {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.45px;
            color: #64748b;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            padding: 10px 12px;
        }
        .table-modern td {
            font-size: 0.85rem;
            padding: 9px 12px;
            vertical-align: middle;
            border-color: #f1f5f9;
        }
        @media (max-width: 576px) {
            .hero-box { padding: 16px; border-radius: 15px; }
            .hero-tile { padding: 10px 12px; }
            .hero-tile-val { font-size: 1.15rem; }
            .table-modern th, .table-modern td { font-size: 0.76rem; padding: 8px 8px; }
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <!-- Hero Caixa Atual -->
    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:38px;height:38px;background:rgba(16,185,129,0.2);color:#34d399;">
                    <i class="bi bi-receipt fs-5"></i>
                </div>
                <div>
                    <div class="d-flex align-items-center gap-2">
                        <h5 class="mb-0 fw-bold">Detalhes do Caixa</h5>
                        <span id="badgeStatus" class="badge rounded-pill <?= $dados['aberto'] ? 'bg-success' : 'bg-warning text-dark' ?>">
                            <?= $dados['aberto'] ? 'ABERTO' : 'FECHADO' ?>
                        </span>
                    </div>
                    <div class="small text-white-50">
                        Operador <strong class="text-white" id="lblOperador"><?= htmlspecialchars($dados['operador']) ?></strong>
                        <span class="mx-1">•</span>
                        Abertura <strong class="text-white" id="lblAbertura"><?= htmlspecialchars($dados['hora_abre']) ?></strong>
                        <span class="mx-1">•</span>
                        <span id="lblAtualizado"><?= htmlspecialchars($dados['atualizado_em']) ?></span>
                    </div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnAtualizar" onclick="atualizarAtualCaixa()">
                    <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
                </button>
                <a href="principal.php" class="btn btn-sm btn-outline-light rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Voltar
                </a>
            </div>
        </div>

        <div class="row g-2 g-md-3 mb-3">
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Total do Caixa</div>
                    <div class="hero-tile-val text-success" id="kpiTotalCaixa">R$ 0,00</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Quartos</div>
                    <div class="hero-tile-val text-white" id="kpiQuartos">R$ 0,00</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Consumo</div>
                    <div class="hero-tile-val text-info" id="kpiConsumo">R$ 0,00</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Hospedagens</div>
                    <div class="hero-tile-val text-white" id="kpiLocacoes">0</div>
                </div>
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2" id="faixaPagamentos"></div>
    </div>

    <!-- Alerta se nenhum caixa estiver aberto -->
    <div id="boxSemCaixa" class="bg-white border rounded-4 p-5 text-center text-muted mb-3 d-none">
        <i class="bi bi-lock fs-1 d-block mb-2 opacity-50"></i>
        <div class="fw-bold text-dark">Nenhum caixa está aberto no momento</div>
        <div class="small mt-1">Consulte os turnos anteriores no <a href="ExtratoDiario.php" class="fw-semibold">Extrato Diário</a>.</div>
    </div>

    <!-- Conteúdo com 2 abas -->
    <div id="conteudoCaixa">
        <div class="tabs-wrap mb-3">
            <ul class="nav nav-pills nav-fill gap-1" id="caixaTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="locacoes-tab" data-bs-toggle="pill" data-bs-target="#locacoes-pane" type="button" role="tab">
                        <i class="bi bi-door-open me-1"></i>Locações <span class="badge bg-white bg-opacity-25 ms-1" id="badgeQtdLoc">0</span>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="vendidos-tab" data-bs-toggle="pill" data-bs-target="#vendidos-pane" type="button" role="tab">
                        <i class="bi bi-box-seam me-1"></i>Produtos Vendidos <span class="badge bg-white bg-opacity-25 ms-1" id="badgeQtdProd">0</span>
                    </button>
                </li>
            </ul>
        </div>

        <div class="tab-content">
            <!-- Aba 1: Locações -->
            <div class="tab-pane fade show active" id="locacoes-pane" role="tabpanel">
                <div class="table-card">
                    <div class="table-responsive">
                        <table class="table table-hover table-modern mb-0">
                            <thead>
                                <tr>
                                    <th class="text-nowrap">Início</th>
                                    <th class="text-nowrap">Fim</th>
                                    <th>Quarto / Item</th>
                                    <th class="text-end text-nowrap">Quarto</th>
                                    <th class="text-end text-nowrap">Consumo</th>
                                    <th class="text-center">A/D</th>
                                    <th class="text-end text-nowrap">Total</th>
                                    <th class="text-end text-danger d-none d-md-table-cell text-nowrap">Desc.</th>
                                    <th class="text-end text-success d-none d-md-table-cell text-nowrap">Acrés.</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyLocacoes"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Aba 2: Produtos Vendidos -->
            <div class="tab-pane fade" id="vendidos-pane" role="tabpanel">
                <div class="table-card mb-3">
                    <div class="table-responsive">
                        <table class="table table-hover table-modern mb-0">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th class="text-center">Qtd</th>
                                    <th class="text-end d-none d-md-table-cell text-nowrap">Unitário</th>
                                    <th class="text-end text-nowrap">Total</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyProdutos"></tbody>
                        </table>
                    </div>
                </div>

                <div class="row g-2 justify-content-end">
                    <div class="col-6 col-md-3">
                        <div class="bg-white border rounded-4 p-3 text-center">
                            <div class="small text-muted text-uppercase fw-bold" style="font-size:0.7rem;">Itens Vendidos</div>
                            <div class="fs-5 fw-bold text-dark mt-1" id="resumoItensVendidos">0</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="rounded-4 p-3 text-center text-white" style="background:linear-gradient(135deg,#059669,#047857);">
                            <div class="small text-white-50 text-uppercase fw-bold" style="font-size:0.7rem;">Total Vendido</div>
                            <div class="fs-5 fw-bold mt-1" id="resumoValorVendido">R$ 0,00</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="application/json" id="atualcaixa-json-data"><?= json_encode($dados, JSON_UNESCAPED_UNICODE) ?></script>
<script>
let dados = JSON.parse(document.getElementById('atualcaixa-json-data').textContent);

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));

function renderizar(d) {
    const t = d.totais || {};
    const badge = document.getElementById('badgeStatus');
    badge.className = 'badge rounded-pill ' + (d.aberto ? 'bg-success' : 'bg-warning text-dark');
    badge.textContent = d.aberto ? 'ABERTO' : 'FECHADO';

    document.getElementById('lblOperador').textContent = d.operador || 'N/A';
    document.getElementById('lblAbertura').textContent = d.hora_abre || '--';
    document.getElementById('lblAtualizado').textContent = d.atualizado_em || '';

    document.getElementById('kpiTotalCaixa').textContent = fmtBRL(t.total_caixa);
    document.getElementById('kpiQuartos').textContent = fmtBRL(t.quartos);
    document.getElementById('kpiConsumo').textContent = fmtBRL(t.consumo_total);
    document.getElementById('kpiLocacoes').textContent = t.qtd_locacoes || 0;

    // Faixa de formas de pagamento + descontos/acréscimos
    const chips = [
        `<span class="pay-chip-dark"><i class="bi bi-cash-stack text-success"></i>Dinheiro: <strong>${fmtBRL(t.dinheiro)}</strong></span>`,
        `<span class="pay-chip-dark"><i class="bi bi-qr-code text-info"></i>Pix: <strong>${fmtBRL(t.pix)}</strong></span>`,
        `<span class="pay-chip-dark"><i class="bi bi-credit-card text-primary"></i>Cartão: <strong>${fmtBRL(t.cartao)}</strong></span>`
    ];
    if ((t.descontos || 0) > 0) {
        chips.push(`<span class="pay-chip-dark text-danger-emphasis"><i class="bi bi-dash-circle text-danger"></i>Desc.: <strong>-${fmtBRL(t.descontos)}</strong></span>`);
    }
    if ((t.acrescimos || 0) > 0) {
        chips.push(`<span class="pay-chip-dark text-success-emphasis"><i class="bi bi-plus-circle text-success"></i>Acrés.: <strong>+${fmtBRL(t.acrescimos)}</strong></span>`);
    }
    document.getElementById('faixaPagamentos').innerHTML = chips.join('');

    document.getElementById('boxSemCaixa').classList.toggle('d-none', Boolean(d.aberto));
    document.getElementById('conteudoCaixa').classList.toggle('d-none', !d.aberto);

    const locs = d.locacoes || [];
    const prods = d.produtos || [];
    document.getElementById('badgeQtdLoc').textContent = locs.length;
    document.getElementById('badgeQtdProd').textContent = prods.length;

    const tbLoc = document.getElementById('tbodyLocacoes');
    if (locs.length > 0) {
        tbLoc.innerHTML = locs.map(l => {
            let adIcon = '';
            if (l.acrescimo > 0 && l.desconto > 0) {
                adIcon = `<i class="bi bi-arrow-up-down text-warning" title="Acrés: ${fmtBRL(l.acrescimo)} | Desc: ${fmtBRL(l.desconto)}"></i>`;
            } else if (l.acrescimo > 0) {
                adIcon = `<i class="bi bi-arrow-up-circle-fill text-success" title="Acréscimo: ${fmtBRL(l.acrescimo)}"></i>`;
            } else if (l.desconto > 0) {
                adIcon = `<i class="bi bi-arrow-down-circle-fill text-danger" title="Desconto: ${fmtBRL(l.desconto)}"></i>`;
            }
            const badgeAvulsa = l.tipo === 'avulsa' ? `<span class="badge bg-info-subtle text-info border border-info-subtle ms-1">Avulsa</span>` : '';
            return `
                <tr>
                    <td class="text-nowrap text-muted">${escHtml(l.inicio)}</td>
                    <td class="text-nowrap text-muted">${escHtml(l.fim)}</td>
                    <td class="fw-semibold">${escHtml(l.quarto)}${badgeAvulsa}</td>
                    <td class="text-end text-nowrap">${fmtBRL(l.valor_quarto)}</td>
                    <td class="text-end text-nowrap">${fmtBRL(l.valor_consumo)}</td>
                    <td class="text-center">${adIcon}</td>
                    <td class="text-end fw-bold text-primary text-nowrap">${fmtBRL(l.total)}</td>
                    <td class="text-end text-danger d-none d-md-table-cell text-nowrap">${l.desconto > 0 ? '-' + fmtBRL(l.desconto) : '—'}</td>
                    <td class="text-end text-success d-none d-md-table-cell text-nowrap">${l.acrescimo > 0 ? '+' + fmtBRL(l.acrescimo) : '—'}</td>
                </tr>`;
        }).join('');
    } else {
        tbLoc.innerHTML = `<tr><td colspan="9" class="text-center text-muted py-4">Nenhuma locação registrada neste caixa ainda.</td></tr>`;
    }

    const tbProd = document.getElementById('tbodyProdutos');
    if (prods.length > 0) {
        tbProd.innerHTML = prods.map(p => `
            <tr>
                <td class="fw-medium">${escHtml(p.descricao)}</td>
                <td class="text-center"><span class="badge bg-primary-subtle text-primary rounded-pill">${p.quantidade}</span></td>
                <td class="text-end d-none d-md-table-cell text-nowrap">${fmtBRL(p.valor_unit)}</td>
                <td class="text-end fw-bold text-nowrap">${fmtBRL(p.valor_total)}</td>
            </tr>`).join('');
    } else {
        tbProd.innerHTML = `<tr><td colspan="4" class="text-center text-muted py-4">Nenhum produto vendido neste caixa ainda.</td></tr>`;
    }

    document.getElementById('resumoItensVendidos').textContent = t.itens_vendidos || 0;
    document.getElementById('resumoValorVendido').textContent = fmtBRL(t.valor_vendido);
}

async function atualizarAtualCaixa() {
    const btn = document.getElementById('btnAtualizar');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...';
    }
    try {
        const d = await fetch('AtualCaixa.php?ajax=1', { credentials: 'same-origin' }).then(r => r.json());
        dados = d;
        renderizar(d);
    } catch (e) {
        console.error(e);
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Atualizar';
        }
    }
}

renderizar(dados);
</script>
</body>
</html>
