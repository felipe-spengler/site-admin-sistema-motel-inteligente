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

if ($conexao === null) {
    die("Erro na conexão com o banco de dados.");
}

function resolverPeriodoConsultas($period, $customInicio = '', $customFim = '') {
    switch ($period) {
        case 'today':
            $ini = date('Y-m-d') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case '7':
            $ini = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case '30':
            $ini = date('Y-m-d', strtotime('-29 days')) . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'last_month':
            $ini = date('Y-m-01', strtotime('-1 month')) . ' 00:00:00';
            $fim = date('Y-m-t', strtotime('-1 month')) . ' 23:59:59';
            break;
        case 'this_year':
            $ini = date('Y-01-01') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'all':
            $ini = '2020-01-01 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
        case 'custom':
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $customInicio) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFim)) {
                $ini = $customInicio . ' 00:00:00';
                $fim = $customFim . ' 23:59:59';
            } else {
                $ini = date('Y-m-01') . ' 00:00:00';
                $fim = date('Y-m-d') . ' 23:59:59';
            }
            break;
        case 'this_month':
        default:
            $ini = date('Y-m-01') . ' 00:00:00';
            $fim = date('Y-m-d') . ' 23:59:59';
            break;
    }
    return [$ini, $fim];
}

function carregarVendasProdutos($conexao, $inicio, $fim) {
    $vendas = [];
    $categoriasMap = [];

    $sqlSuites = "
        SELECT
            rv.idproduto,
            COALESCE(NULLIF(TRIM(p.descricao), ''), CONCAT('Produto #', rv.idproduto)) AS descricao,
            COALESCE(NULLIF(TRIM(p.categoria), ''), 'Sem categoria') AS categoria,
            COALESCE(p.estoque, 0) AS estoque,
            rv.quantidade,
            rv.valorunidade,
            rv.valortotal,
            COALESCE(rl.horafim, rl.horainicio) AS data_venda,
            rl.numquarto,
            rl.idcaixaatual,
            rl.idlocacao
        FROM registravendido rv
        INNER JOIN registralocado rl ON rv.idlocacao = rl.idlocacao
        LEFT JOIN produtos p ON rv.idproduto = p.idproduto
        WHERE rl.horainicio >= ? AND rl.horainicio <= ?
          AND rl.valorquarto IS NOT NULL
        ORDER BY data_venda DESC
    ";
    $stmt = $conexao->prepare($sqlSuites);
    if ($stmt) {
        $stmt->bind_param("ss", $inicio, $fim);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $qtd = (int)$row['quantidade'];
            $vUnit = (float)$row['valorunidade'];
            $vTot = (float)$row['valortotal'];
            if ($vTot <= 0 && $qtd > 0 && $vUnit > 0) $vTot = $qtd * $vUnit;
            $ts = !empty($row['data_venda']) ? strtotime($row['data_venda']) : 0;
            $cat = $row['categoria'];
            $categoriasMap[$cat] = true;
            $vendas[] = [
                'id' => (int)$row['idproduto'],
                'desc' => $row['descricao'],
                'cat' => $cat,
                'est' => (int)$row['estoque'],
                'qtd' => $qtd,
                'vUnit' => round($vUnit, 2),
                'vTot' => round($vTot, 2),
                'ts' => $ts,
                'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                'orig' => 'suite',
                'origLbl' => 'Suíte ' . (int)$row['numquarto'],
                'cx' => (int)$row['idcaixaatual'],
                'loc' => (int)$row['idlocacao']
            ];
        }
        $stmt->close();
    }

    $sqlAvulsas = "
        SELECT
            va.idproduto,
            COALESCE(NULLIF(TRIM(va.descricao), ''), p.descricao, CONCAT('Produto #', va.idproduto)) AS descricao,
            COALESCE(NULLIF(TRIM(p.categoria), ''), 'Avulsa') AS categoria,
            COALESCE(p.estoque, 0) AS estoque,
            va.quantidade,
            va.valorunidade,
            va.valortotal,
            va.horario,
            va.formapagamento,
            va.idcaixa
        FROM vendas_avulsas va
        LEFT JOIN produtos p ON va.idproduto = p.idproduto
        WHERE va.horario >= ? AND va.horario <= ?
          AND COALESCE(va.tipo, '') != 'adiantamento'
        ORDER BY va.horario DESC
    ";
    $stmtAv = @$conexao->prepare($sqlAvulsas);
    if ($stmtAv) {
        $stmtAv->bind_param("ss", $inicio, $fim);
        if (@$stmtAv->execute()) {
            $resAv = $stmtAv->get_result();
            while ($row = $resAv->fetch_assoc()) {
                $qtd = (int)$row['quantidade'];
                $vUnit = (float)$row['valorunidade'];
                $vTot = (float)$row['valortotal'];
                if ($vTot <= 0 && $qtd > 0 && $vUnit > 0) $vTot = $qtd * $vUnit;
                $ts = !empty($row['horario']) ? strtotime($row['horario']) : 0;
                $cat = $row['categoria'];
                $categoriasMap[$cat] = true;
                $forma = trim((string)($row['formapagamento'] ?? ''));
                $vendas[] = [
                    'id' => (int)$row['idproduto'],
                    'desc' => $row['descricao'],
                    'cat' => $cat,
                    'est' => (int)$row['estoque'],
                    'qtd' => $qtd,
                    'vUnit' => round($vUnit, 2),
                    'vTot' => round($vTot, 2),
                    'ts' => $ts,
                    'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                    'orig' => 'avulsa',
                    'origLbl' => $forma !== '' ? ("Avulsa ($forma)") : 'Avulsa',
                    'cx' => (int)$row['idcaixa'],
                    'loc' => 0
                ];
            }
        }
        $stmtAv->close();
    }

    $categorias = array_keys($categoriasMap);
    sort($categorias, SORT_NATURAL | SORT_FLAG_CASE);

    return [
        'data_inicio_fmt' => date('d/m/Y', strtotime($inicio)),
        'data_fim_fmt' => date('d/m/Y', strtotime($fim)),
        'data_inicio_iso' => date('Y-m-d', strtotime($inicio)),
        'data_fim_iso' => date('Y-m-d', strtotime($fim)),
        'categorias' => $categorias,
        'vendas' => $vendas
    ];
}

function carregarLocacoesRelatorio($conexao, $inicio, $fim) {
    $locacoes = [];
    $suitesMap = [];
    $catsMap = [];
    $caixasMap = [];

    $sql = "
        SELECT
            rl.idlocacao,
            rl.idcaixaatual,
            rl.numquarto,
            COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto,
            rl.horainicio,
            rl.horafim,
            COALESCE(rl.valorquarto, 0) AS valorquarto,
            COALESCE(rl.valorconsumo, 0) AS valorconsumo,
            COALESCE(rl.pagodinheiro, 0) AS pagodinheiro,
            COALESCE(rl.pagopix, 0) AS pagopix,
            COALESCE(rl.pagocartao, 0) AS pagocartao,
            rl.periodo_locado
        FROM registralocado rl
        LEFT JOIN quartos q ON rl.numquarto = q.numeroquarto
        WHERE rl.horainicio >= ? AND rl.horainicio <= ?
          AND rl.valorquarto IS NOT NULL
        ORDER BY rl.horainicio DESC
    ";

    $stmt = $conexao->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("ss", $inicio, $fim);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $iniTs = !empty($r['horainicio']) ? strtotime($r['horainicio']) : 0;
            $fimTs = !empty($r['horafim']) ? strtotime($r['horafim']) : 0;
            $durMin = ($iniTs && $fimTs && $fimTs > $iniTs) ? (int)max(1, round(($fimTs - $iniTs) / 60)) : 0;

            $pStr = strtolower((string)($r['periodo_locado'] ?? ''));
            $isPernoite = (strpos($pStr, 'pernoite') !== false) || ($durMin >= 360);
            $mod = $isPernoite ? 'Pernoite' : 'Período';

            $vq = round((float)$r['valorquarto'], 2);
            $vc = round((float)$r['valorconsumo'], 2);
            $vt = round($vq + $vc, 2);

            $din = round((float)$r['pagodinheiro'], 2);
            $pix = round((float)$r['pagopix'], 2);
            $car = round((float)$r['pagocartao'], 2);

            $formas = [];
            if ($pix > 0.009) $formas[] = 'PIX';
            if ($car > 0.009) $formas[] = 'Cartão';
            if ($din > 0.009) $formas[] = 'Dinheiro';
            $pagLbl = empty($formas) ? '—' : implode(' + ', $formas);

            $numQ = (int)$r['numquarto'];
            $cat = $r['tipoquarto'];
            $cx = (int)$r['idcaixaatual'];

            $suitesMap[$numQ] = true;
            $catsMap[$cat] = true;
            if ($cx > 0) $caixasMap[$cx] = true;

            $locacoes[] = [
                'id' => (int)$r['idlocacao'],
                'cx' => $cx,
                'q' => $numQ,
                'cat' => $cat,
                'iniTs' => $iniTs,
                'ini' => $iniTs ? date('d/m/Y H:i', $iniTs) : '—',
                'fimTs' => $fimTs,
                'fim' => $fimTs ? date('d/m/Y H:i', $fimTs) : '—',
                'dur' => $durMin,
                'mod' => $mod,
                'vq' => $vq,
                'vc' => $vc,
                'vt' => $vt,
                'din' => $din,
                'pix' => $pix,
                'car' => $car,
                'pag' => $pagLbl,
                'misto' => count($formas) > 1 ? 1 : 0
            ];
        }
        $stmt->close();
    }

    $suites = array_keys($suitesMap);
    sort($suites, SORT_NUMERIC);
    $cats = array_keys($catsMap);
    sort($cats, SORT_NATURAL | SORT_FLAG_CASE);
    $caixas = array_keys($caixasMap);
    rsort($caixas, SORT_NUMERIC);

    return [
        'data_inicio_fmt' => date('d/m/Y', strtotime($inicio)),
        'data_fim_fmt' => date('d/m/Y', strtotime($fim)),
        'data_inicio_iso' => date('Y-m-d', strtotime($inicio)),
        'data_fim_iso' => date('Y-m-d', strtotime($fim)),
        'suites' => $suites,
        'categorias' => $cats,
        'caixas' => $caixas,
        'locacoes' => $locacoes
    ];
}

// ==================== ENDPOINTS AJAX ====================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ajax = $_GET['ajax'];

    if ($ajax === 'produtos' || $ajax === 'locacoes') {
        $period = $_GET['period'] ?? 'this_month';
        $cIni = $_GET['data_inicio'] ?? '';
        $cFim = $_GET['data_fim'] ?? '';
        list($ini, $fim) = resolverPeriodoConsultas($period, $cIni, $cFim);
        $payload = ($ajax === 'produtos')
            ? carregarVendasProdutos($conexao, $ini, $fim)
            : carregarLocacoesRelatorio($conexao, $ini, $fim);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($ajax === 'historico_produto') {
        $idProd = isset($_GET['idproduto']) ? (int)$_GET['idproduto'] : 0;
        if ($idProd <= 0) {
            echo json_encode(['ok' => false]);
            exit;
        }
        $info = ['id' => $idProd, 'desc' => "Produto #$idProd", 'cat' => 'Sem categoria', 'est' => 0, 'preco' => 0];
        $stmtP = $conexao->prepare("SELECT descricao, categoria, estoque, valorproduto FROM produtos WHERE idproduto = ? LIMIT 1");
        if ($stmtP) {
            $stmtP->bind_param("i", $idProd);
            $stmtP->execute();
            $resP = $stmtP->get_result();
            if ($rowP = $resP->fetch_assoc()) {
                $info['desc'] = $rowP['descricao'] ?: $info['desc'];
                $info['cat'] = trim((string)($rowP['categoria'] ?? '')) ?: 'Sem categoria';
                $info['est'] = (int)$rowP['estoque'];
                $info['preco'] = (float)$rowP['valorproduto'];
            }
            $stmtP->close();
        }

        $historico = [];
        $sqlHS = "
            SELECT COALESCE(rl.horafim, rl.horainicio) AS data_venda,
                   rl.numquarto, rl.idcaixaatual, rl.idlocacao,
                   rv.quantidade, rv.valorunidade, rv.valortotal
            FROM registravendido rv
            INNER JOIN registralocado rl ON rv.idlocacao = rl.idlocacao
            WHERE rv.idproduto = ?
            ORDER BY data_venda DESC
            LIMIT 60
        ";
        $stmtHS = $conexao->prepare($sqlHS);
        if ($stmtHS) {
            $stmtHS->bind_param("i", $idProd);
            $stmtHS->execute();
            $resHS = $stmtHS->get_result();
            while ($r = $resHS->fetch_assoc()) {
                $ts = !empty($r['data_venda']) ? strtotime($r['data_venda']) : 0;
                $qtd = (int)$r['quantidade'];
                $vu = (float)$r['valorunidade'];
                $vt = (float)$r['valortotal'] > 0 ? (float)$r['valortotal'] : ($qtd * $vu);
                $historico[] = [
                    'ts' => $ts,
                    'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                    'orig' => 'Suíte ' . (int)$r['numquarto'],
                    'cx' => (int)$r['idcaixaatual'],
                    'loc' => (int)$r['idlocacao'],
                    'qtd' => $qtd,
                    'vUnit' => round($vu, 2),
                    'vTot' => round($vt, 2)
                ];
            }
            $stmtHS->close();
        }

        $sqlHA = "
            SELECT horario, formapagamento, idcaixa, quantidade, valorunidade, valortotal
            FROM vendas_avulsas
            WHERE idproduto = ? AND COALESCE(tipo, '') != 'adiantamento'
            ORDER BY horario DESC
            LIMIT 60
        ";
        $stmtHA = @$conexao->prepare($sqlHA);
        if ($stmtHA) {
            $stmtHA->bind_param("i", $idProd);
            if (@$stmtHA->execute()) {
                $resHA = $stmtHA->get_result();
                while ($r = $resHA->fetch_assoc()) {
                    $ts = !empty($r['horario']) ? strtotime($r['horario']) : 0;
                    $qtd = (int)$r['quantidade'];
                    $vu = (float)$r['valorunidade'];
                    $vt = (float)$r['valortotal'] > 0 ? (float)$r['valortotal'] : ($qtd * $vu);
                    $fp = trim((string)($r['formapagamento'] ?? ''));
                    $historico[] = [
                        'ts' => $ts,
                        'dt' => $ts ? date('d/m/Y H:i', $ts) : '—',
                        'orig' => $fp !== '' ? "Avulsa ($fp)" : 'Avulsa',
                        'cx' => (int)$r['idcaixa'],
                        'loc' => 0,
                        'qtd' => $qtd,
                        'vUnit' => round($vu, 2),
                        'vTot' => round($vt, 2)
                    ];
                }
            }
            $stmtHA->close();
        }

        usort($historico, fn($a, $b) => $b['ts'] <=> $a['ts']);
        $historico = array_slice($historico, 0, 60);

        echo json_encode([
            'ok' => true,
            'produto' => $info,
            'ultima_venda_geral' => !empty($historico) ? $historico[0]['dt'] : 'Nunca vendido',
            'ultima_origem_geral' => !empty($historico) ? $historico[0]['orig'] : '—',
            'historico' => $historico
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($ajax === 'detalhes_locacao') {
        $idLoc = isset($_GET['idlocacao']) ? (int)$_GET['idlocacao'] : 0;
        if ($idLoc <= 0) {
            echo json_encode(['ok' => false]);
            exit;
        }

        $loc = null;
        $stmtL = $conexao->prepare("SELECT rl.*, COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto FROM registralocado rl LEFT JOIN quartos q ON rl.numquarto = q.numeroquarto WHERE rl.idlocacao = ? LIMIT 1");
        if ($stmtL) {
            $stmtL->bind_param("i", $idLoc);
            $stmtL->execute();
            $resL = $stmtL->get_result();
            if ($r = $resL->fetch_assoc()) {
                $iniTs = !empty($r['horainicio']) ? strtotime($r['horainicio']) : 0;
                $fimTs = !empty($r['horafim']) ? strtotime($r['horafim']) : 0;
                $durMin = ($iniTs && $fimTs && $fimTs > $iniTs) ? (int)max(1, round(($fimTs - $iniTs) / 60)) : 0;
                $loc = [
                    'id' => (int)$r['idlocacao'],
                    'cx' => (int)$r['idcaixaatual'],
                    'q' => (int)$r['numquarto'],
                    'cat' => $r['tipoquarto'],
                    'ini' => $iniTs ? date('d/m/Y H:i', $iniTs) : '—',
                    'fim' => $fimTs ? date('d/m/Y H:i', $fimTs) : '—',
                    'dur' => $durMin,
                    'pessoas' => (int)($r['numpessoas'] ?? 2),
                    'vq' => round((float)$r['valorquarto'], 2),
                    'vc' => round((float)$r['valorconsumo'], 2),
                    'vt' => round((float)$r['valorquarto'] + (float)$r['valorconsumo'], 2),
                    'din' => round((float)$r['pagodinheiro'], 2),
                    'pix' => round((float)$r['pagopix'], 2),
                    'car' => round((float)$r['pagocartao'], 2)
                ];
            }
            $stmtL->close();
        }
        if (!$loc) {
            echo json_encode(['ok' => false]);
            exit;
        }

        $itens = [];
        $stmtI = $conexao->prepare("SELECT rv.idproduto, COALESCE(NULLIF(TRIM(p.descricao), ''), CONCAT('Produto #', rv.idproduto)) AS descricao, rv.quantidade, rv.valorunidade, rv.valortotal FROM registravendido rv LEFT JOIN produtos p ON rv.idproduto = p.idproduto WHERE rv.idlocacao = ? ORDER BY rv.id ASC");
        if ($stmtI) {
            $stmtI->bind_param("i", $idLoc);
            $stmtI->execute();
            $resI = $stmtI->get_result();
            while ($ri = $resI->fetch_assoc()) {
                $q = (int)$ri['quantidade'];
                $vu = (float)$ri['valorunidade'];
                $vt = (float)$ri['valortotal'] > 0 ? (float)$ri['valortotal'] : ($q * $vu);
                $itens[] = [
                    'id' => (int)$ri['idproduto'],
                    'desc' => $ri['descricao'],
                    'qtd' => $q,
                    'vUnit' => round($vu, 2),
                    'vTot' => round($vt, 2)
                ];
            }
            $stmtI->close();
        }

        $justificativas = [];
        $stmtJ = @$conexao->prepare("SELECT tipo, valor, motivo FROM justificativa WHERE idlocacao = ?");
        if ($stmtJ) {
            $stmtJ->bind_param("i", $idLoc);
            if (@$stmtJ->execute()) {
                $resJ = $stmtJ->get_result();
                while ($rj = $resJ->fetch_assoc()) {
                    $justificativas[] = [
                        'tipo' => $rj['tipo'],
                        'valor' => round((float)$rj['valor'], 2),
                        'motivo' => $rj['motivo']
                    ];
                }
            }
            $stmtJ->close();
        }

        echo json_encode([
            'ok' => true,
            'locacao' => $loc,
            'itens' => $itens,
            'justificativas' => $justificativas
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['ok' => false]);
    exit;
}

// Carga inicial (aba solicitada ou produtos)
$abaInicial = (isset($_GET['tab']) && $_GET['tab'] === 'locacoes') ? 'locacoes' : 'produtos';
$selectedPeriod = $_GET['period'] ?? 'this_month';
list($dataInicio, $dataFim) = resolverPeriodoConsultas($selectedPeriod);
$initialProdutos = carregarVendasProdutos($conexao, $dataInicio, $dataFim);
$initialLocacoes = carregarLocacoesRelatorio($conexao, $dataInicio, $dataFim);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consultas: Produtos e Locações - Motel Inteligente</title>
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
            --primary: #2563eb;
            --emerald: #059669;
            --cyan: #0891b2;
            --amber: #d97706;
            --purple: #7c3aed;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
            padding-bottom: 96px;
        }
        .page-hero {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            border-radius: 16px;
            padding: 20px 24px;
            box-shadow: 0 12px 28px -12px rgba(15, 23, 42, 0.35);
        }
        .tab-switcher {
            display: inline-flex;
            background: #e2e8f0;
            padding: 4px;
            border-radius: 12px;
            gap: 4px;
        }
        .tab-pill {
            border: none;
            background: transparent;
            color: #475569;
            font-weight: 700;
            font-size: 0.9rem;
            padding: 9px 18px;
            border-radius: 9px;
            transition: all 0.18s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .tab-pill:hover { color: #0f172a; }
        .tab-pill.active {
            background: #ffffff;
            color: #0f172a;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.1);
        }
        .tab-count {
            font-size: 0.72rem;
            padding: 2px 7px;
            border-radius: 999px;
            background: #e2e8f0;
            color: #334155;
        }
        .tab-pill.active .tab-count {
            background: #dbeafe;
            color: #1d4ed8;
        }
        .glass-panel {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 15px 18px;
            box-shadow: 0 6px 18px -10px rgba(15, 23, 42, 0.08);
        }
        .kpi-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 13px 15px;
            height: 100%;
            box-shadow: 0 6px 16px -10px rgba(15, 23, 42, 0.07);
            border-left-width: 4px;
        }
        .kpi-label {
            font-size: 0.7rem;
            color: var(--text-muted);
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 3px;
        }
        .kpi-value {
            font-size: 1.32rem;
            font-weight: 800;
            color: var(--text-main);
            line-height: 1.2;
        }
        @media (min-width: 992px) { .kpi-value { font-size: 1.5rem; } }
        .period-chip {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
            font-weight: 600;
            font-size: 0.8rem;
            border-radius: 999px;
            padding: 5px 13px;
            transition: all 0.15s ease;
        }
        .period-chip:hover { background: #e2e8f0; color: #0f172a; }
        .period-chip.active { background: #0f172a; border-color: #0f172a; color: #fff; }
        .table-card {
            background: #fff;
            border: 1px solid var(--card-border);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 8px 20px -12px rgba(15, 23, 42, 0.1);
        }
        .report-table { margin-bottom: 0; font-size: 0.87rem; }
        .report-table thead th {
            background: #f8fafc;
            color: #334155;
            font-weight: 700;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 2px solid #e2e8f0;
            padding: 11px 9px;
            white-space: nowrap;
            cursor: pointer;
            user-select: none;
            transition: background 0.12s;
        }
        .report-table thead th:hover { background: #eef2ff; color: var(--primary); }
        .report-table thead th.sorted { background: #eff6ff; color: var(--primary); }
        .sort-icon { display: inline-block; margin-left: 4px; opacity: 0.35; font-size: 0.72rem; }
        th.sorted .sort-icon { opacity: 1; }
        .report-table tbody tr { cursor: pointer; transition: background 0.1s; }
        .report-table tbody tr:hover { background: #f1f5f9 !important; }
        .report-table tbody td { padding: 9px; vertical-align: middle; border-color: #f1f5f9; }
        .badge-soft-blue { background: #dbeafe; color: #1d4ed8; font-weight: 700; }
        .badge-soft-purple { background: #ede9fe; color: #6d28d9; font-weight: 700; }
        .badge-soft-slate { background: #f1f5f9; color: #475569; font-weight: 600; }
        .badge-soft-green { background: #dcfce7; color: #15803d; font-weight: 600; }
        .badge-soft-red { background: #fee2e2; color: #b91c1c; font-weight: 700; }
        .badge-soft-amber { background: #fef3c7; color: #b45309; font-weight: 700; }
        .mode-btn.active { background: var(--primary) !important; color: #fff !important; border-color: var(--primary) !important; }
        @media print {
            .no-print, .mi-bottom-nav { display: none !important; }
            body { padding-bottom: 0; background: #fff; }
        }
    </style>
</head>
<body>

<div class="container-xl py-3">
    <!-- Hero Header -->
    <div class="page-hero mb-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <i class="bi bi-search-heart-fill fs-4 text-info"></i>
                <h4 class="mb-0 fw-bold">Consultas: Produtos &amp; Locações</h4>
            </div>
            <div class="small text-white-50">
                Período: <strong class="text-white" id="lblPeriodoAtivo"><?= htmlspecialchars($initialProdutos['data_inicio_fmt']) ?> a <?= htmlspecialchars($initialProdutos['data_fim_fmt']) ?></strong>
                &nbsp;•&nbsp; Clique em qualquer coluna para ordenar ou em uma linha para detalhar
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2 no-print">
            <button type="button" class="btn btn-success btn-sm fw-semibold" onclick="exportarCSVAtivo()">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i> Excel (CSV)
            </button>
            <button type="button" class="btn btn-light btn-sm fw-semibold" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> Imprimir
            </button>
        </div>
    </div>

    <!-- Barra de Abas + Período Compartilhado -->
    <div class="glass-panel mb-3 no-print">
        <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 pb-3 mb-3 border-bottom">
            <div class="tab-switcher" role="tablist">
                <button type="button" class="tab-pill <?= $abaInicial === 'produtos' ? 'active' : '' ?>" id="tabBtnProdutos" onclick="trocarAba('produtos')">
                    <i class="bi bi-box-seam-fill text-primary"></i>
                    <span>Produtos Vendidos</span>
                    <span class="tab-count" id="badgeCountProd">0</span>
                </button>
                <button type="button" class="tab-pill <?= $abaInicial === 'locacoes' ? 'active' : '' ?>" id="tabBtnLocacoes" onclick="trocarAba('locacoes')">
                    <i class="bi bi-door-open-fill text-success"></i>
                    <span>Locações</span>
                    <span class="tab-count" id="badgeCountLoc">0</span>
                </button>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <input type="date" id="inpDataInicio" class="form-control form-control-sm" style="width: 142px;" value="<?= htmlspecialchars($initialProdutos['data_inicio_iso']) ?>">
                <span class="small text-muted fw-semibold">até</span>
                <input type="date" id="inpDataFim" class="form-control form-control-sm" style="width: 142px;" value="<?= htmlspecialchars($initialProdutos['data_fim_iso']) ?>">
                <button type="button" class="btn btn-primary btn-sm fw-semibold px-3" id="btnConsultar" onclick="carregarPeriodo('custom')">
                    <i class="bi bi-search me-1"></i> Consultar
                </button>
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2" id="periodChips">
            <button type="button" class="period-chip" data-period="today">Hoje</button>
            <button type="button" class="period-chip" data-period="7">7 dias</button>
            <button type="button" class="period-chip active" data-period="this_month">Este Mês</button>
            <button type="button" class="period-chip" data-period="last_month">Mês Passado</button>
            <button type="button" class="period-chip" data-period="this_year">Este Ano</button>
            <button type="button" class="period-chip" data-period="all">Todo Período</button>
        </div>
    </div>

    <!-- ==================== ABA 1: PRODUTOS VENDIDOS ==================== -->
    <div id="paneProdutos" class="<?= $abaInicial === 'produtos' ? '' : 'd-none' ?>">
        <div class="glass-panel mb-3 no-print">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold text-muted mb-1">Buscar Produto (código ou nome)</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" id="pTxtBusca" class="form-control" placeholder="Ex: cigarro, cerveja, água, 15..." autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" onclick="document.getElementById('pTxtBusca').value=''; renderProdutos();"><i class="bi bi-x-lg"></i></button>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-bold text-muted mb-1">Categoria</label>
                    <select id="pSelCategoria" class="form-select form-select-sm"><option value="all">Todas</option></select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-bold text-muted mb-1">Origem</label>
                    <select id="pSelOrigem" class="form-select form-select-sm">
                        <option value="all">Todas (Suítes + Avulsas)</option>
                        <option value="suite">Somente Suítes</option>
                        <option value="avulsa">Somente Avulsas</option>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold text-muted mb-1">Modo de Visualização</label>
                    <div class="btn-group btn-group-sm w-100">
                        <button type="button" class="btn btn-outline-primary fw-semibold mode-btn active" id="pBtnConsolidado" onclick="setModoProdutos('consolidado')">
                            <i class="bi bi-bar-chart-steps me-1"></i> Consolidado
                        </button>
                        <button type="button" class="btn btn-outline-primary fw-semibold mode-btn" id="pBtnDetalhado" onclick="setModoProdutos('detalhado')">
                            <i class="bi bi-clock-history me-1"></i> Venda a Venda
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-2 g-md-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--emerald);">
                    <div class="kpi-label">Faturamento Filtrado</div>
                    <div class="kpi-value text-success" id="pKpiFat">R$ 0,00</div>
                    <div class="small text-muted">Produtos exibidos</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--primary);">
                    <div class="kpi-label">Unidades Vendidas</div>
                    <div class="kpi-value text-primary" id="pKpiUn">0 un</div>
                    <div class="small text-muted">Soma das quantidades</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--purple);">
                    <div class="kpi-label">Itens / Registros</div>
                    <div class="kpi-value" style="color: var(--purple);" id="pKpiItens">0</div>
                    <div class="small text-muted" id="pKpiItensSub">Produtos distintos</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card" style="border-left-color: var(--amber);">
                    <div class="kpi-label">Destaque / Última Venda</div>
                    <div class="kpi-value fs-6" id="pKpiDestaque">—</div>
                    <div class="small text-muted text-truncate" id="pKpiDestaqueSub">Sem vendas no filtro</div>
                </div>
            </div>
        </div>

        <div class="table-card">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom bg-light">
                <span class="small fw-semibold text-muted" id="pLblResumo">Carregando...</span>
                <span class="small text-muted d-none d-md-inline"><i class="bi bi-arrow-down-up me-1"></i> Clique no título para ordenar • Clique no item p/ histórico</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover report-table">
                    <thead id="pThead"></thead>
                    <tbody id="pTbody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ==================== ABA 2: LOCAÇÕES ==================== -->
    <div id="paneLocacoes" class="<?= $abaInicial === 'locacoes' ? '' : 'd-none' ?>">
        <div class="glass-panel mb-3 no-print">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-bold text-muted mb-1">Busca Rápida</label>
                    <input type="text" id="lTxtBusca" class="form-control form-control-sm" placeholder="ID, suíte, caixa, categoria..." autocomplete="off">
                </div>
                <div class="col-4 col-md-1">
                    <label class="form-label small fw-bold text-muted mb-1">Suíte</label>
                    <select id="lSelSuite" class="form-select form-select-sm"><option value="all">Todas</option></select>
                </div>
                <div class="col-8 col-md-2">
                    <label class="form-label small fw-bold text-muted mb-1">Categoria</label>
                    <select id="lSelCategoria" class="form-select form-select-sm"><option value="all">Todas</option></select>
                </div>
                <div class="col-4 col-md-1">
                    <label class="form-label small fw-bold text-muted mb-1">Caixa</label>
                    <select id="lSelCaixa" class="form-select form-select-sm"><option value="all">Todos</option></select>
                </div>
                <div class="col-4 col-md-2">
                    <label class="form-label small fw-bold text-muted mb-1">Pagamento</label>
                    <select id="lSelPagamento" class="form-select form-select-sm">
                        <option value="all">Todos</option>
                        <option value="pix">PIX</option>
                        <option value="cartao">Cartão</option>
                        <option value="dinheiro">Dinheiro</option>
                        <option value="misto">Misto</option>
                    </select>
                </div>
                <div class="col-4 col-md-1">
                    <label class="form-label small fw-bold text-muted mb-1">Consumo</label>
                    <select id="lSelConsumo" class="form-select form-select-sm">
                        <option value="all">Todos</option>
                        <option value="com">Com</option>
                        <option value="sem">Sem</option>
                    </select>
                </div>
                <div class="col-8 col-md-1">
                    <label class="form-label small fw-bold text-muted mb-1">Tipo</label>
                    <select id="lSelModalidade" class="form-select form-select-sm">
                        <option value="all">Todos</option>
                        <option value="Período">Período</option>
                        <option value="Pernoite">Pernoite</option>
                    </select>
                </div>
                <div class="col-4 col-md-1 d-grid">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="limparFiltrosLocacoes()">Limpar</button>
                </div>
            </div>
        </div>

        <div class="row row-cols-2 row-cols-lg-5 g-2 g-md-3 mb-3">
            <div class="col">
                <div class="kpi-card" style="border-left-color: var(--primary);">
                    <div class="kpi-label">Total Locações</div>
                    <div class="kpi-value text-primary" id="lKpiQtd">0</div>
                    <div class="small text-muted" id="lKpiQtdSub">0 pernoites</div>
                </div>
            </div>
            <div class="col">
                <div class="kpi-card" style="border-left-color: var(--emerald);">
                    <div class="kpi-label">Faturamento Total</div>
                    <div class="kpi-value text-success" id="lKpiTotal">R$ 0,00</div>
                    <div class="small text-muted text-truncate" id="lKpiTotalSub">PIX / Cart / Din</div>
                </div>
            </div>
            <div class="col">
                <div class="kpi-card" style="border-left-color: var(--cyan);">
                    <div class="kpi-label">Receita Quartos</div>
                    <div class="kpi-value" style="color: var(--cyan);" id="lKpiQuartos">R$ 0,00</div>
                    <div class="small text-muted" id="lKpiQuartosSub">0,0% do total</div>
                </div>
            </div>
            <div class="col">
                <div class="kpi-card" style="border-left-color: var(--purple);">
                    <div class="kpi-label">Receita Consumo</div>
                    <div class="kpi-value" style="color: var(--purple);" id="lKpiConsumo">R$ 0,00</div>
                    <div class="small text-muted" id="lKpiConsumoSub">0% consumiram</div>
                </div>
            </div>
            <div class="col col-12">
                <div class="kpi-card" style="border-left-color: var(--amber);">
                    <div class="kpi-label">Ticket Médio</div>
                    <div class="kpi-value" style="color: var(--amber);" id="lKpiTicket">R$ 0,00</div>
                    <div class="small text-muted" id="lKpiTicketSub">Permanência: —</div>
                </div>
            </div>
        </div>

        <div class="table-card">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom bg-light">
                <span class="small fw-semibold text-muted" id="lLblResumo">Carregando...</span>
                <span class="small text-muted d-none d-md-inline"><i class="bi bi-arrow-down-up me-1"></i> Clique no título para ordenar • Clique na linha p/ detalhes</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover report-table">
                    <thead id="lThead"></thead>
                    <tbody id="lTbody"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Histórico do Produto -->
<div class="modal fade" id="modalHistorico" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modProdTitulo">Histórico do Produto</h5>
                    <small class="text-white-50" id="modProdSub">Carregando...</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <div class="row g-2 mb-3">
                    <div class="col-4"><div class="kpi-card" style="border-left-color: var(--primary);"><div class="kpi-label">No Período</div><div class="kpi-value fs-5 text-primary" id="modProdPer">0 un</div></div></div>
                    <div class="col-4"><div class="kpi-card" style="border-left-color: var(--emerald);"><div class="kpi-label">Receita Período</div><div class="kpi-value fs-5 text-success" id="modProdRec">R$ 0,00</div></div></div>
                    <div class="col-4"><div class="kpi-card" style="border-left-color: var(--amber);"><div class="kpi-label">Última Venda Geral</div><div class="kpi-value fs-6" id="modProdUlt">—</div><div class="small text-muted" id="modProdUltOrig"></div></div></div>
                </div>
                <div class="bg-white rounded-3 border overflow-hidden">
                    <div class="px-3 py-2 bg-light border-bottom small fw-bold text-muted">Últimas vendas registradas (histórico geral)</div>
                    <div class="table-responsive" style="max-height: 360px;">
                        <table class="table table-sm table-striped mb-0 small">
                            <thead class="table-light sticky-top">
                                <tr><th>Data / Hora</th><th>Origem</th><th class="text-center">Caixa</th><th class="text-center">Qtd</th><th class="text-end">Unit.</th><th class="text-end">Total</th></tr>
                            </thead>
                            <tbody id="modProdTbody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-white"><button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Fechar</button></div>
        </div>
    </div>
</div>

<!-- Modal Detalhes da Locação -->
<div class="modal fade" id="modalLocacao" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: #0f172a;">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modLocTitulo">Detalhes da Locação</h5>
                    <small class="text-white-50" id="modLocSub">Carregando...</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light" id="modLocBody"></div>
            <div class="modal-footer bg-white"><button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Fechar</button></div>
        </div>
    </div>
</div>

<?php include 'menu.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const initProd = <?= json_encode($initialProdutos, JSON_UNESCAPED_UNICODE) ?>;
const initLoc = <?= json_encode($initialLocacoes, JSON_UNESCAPED_UNICODE) ?>;

let abaAtiva = <?= json_encode($abaInicial) ?>;
let periodoAtual = 'this_month';

// Estado Produtos
let vendasPeriodo = [];
let pModo = 'consolidado';
let pSort = { col: 'qtd', dir: 'desc' };
let pLinhas = [];

// Estado Locações
let locacoesPeriodo = [];
let lSort = { col: 'iniTs', dir: 'desc' };
let lLinhas = [];

let modalHist = null, modalLoc = null;

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const fmtPct = (v) => (Number(v) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
const fmtDur = (min) => { const m = Number(min) || 0; if (m <= 0) return '—'; const h = Math.floor(m / 60), r = m % 60; return h === 0 ? `${r}m` : `${h}h ${String(r).padStart(2, '0')}m`; };
const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

const P_COLS_CONS = [
    { key: 'id', label: 'Cód', align: 'center', type: 'num' },
    { key: 'desc', label: 'Produto', align: 'start', type: 'str' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'qtd', label: 'Qtd Vendida', align: 'center', type: 'num' },
    { key: 'vendas', label: 'Vendas', align: 'center', type: 'num' },
    { key: 'vUnit', label: 'Vlr Unit.', align: 'end', type: 'num' },
    { key: 'vTot', label: 'Vlr Total', align: 'end', type: 'num' },
    { key: 'pct', label: '% Fat.', align: 'end', type: 'num' },
    { key: 'ultTs', label: 'Última Venda', align: 'center', type: 'num' },
    { key: 'est', label: 'Estoque', align: 'center', type: 'num' }
];
const P_COLS_DET = [
    { key: 'ts', label: 'Data / Hora', align: 'center', type: 'num' },
    { key: 'id', label: 'Cód', align: 'center', type: 'num' },
    { key: 'desc', label: 'Produto', align: 'start', type: 'str' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'origLbl', label: 'Origem', align: 'center', type: 'str' },
    { key: 'cx', label: 'Caixa', align: 'center', type: 'num' },
    { key: 'qtd', label: 'Qtd', align: 'center', type: 'num' },
    { key: 'vUnit', label: 'Vlr Unit.', align: 'end', type: 'num' },
    { key: 'vTot', label: 'Vlr Total', align: 'end', type: 'num' }
];
const L_COLS = [
    { key: 'id', label: 'ID', align: 'center', type: 'num' },
    { key: 'cx', label: 'Caixa', align: 'center', type: 'num' },
    { key: 'iniTs', label: 'Início', align: 'center', type: 'num' },
    { key: 'fimTs', label: 'Término', align: 'center', type: 'num' },
    { key: 'dur', label: 'Duração', align: 'center', type: 'num' },
    { key: 'q', label: 'Suíte', align: 'center', type: 'num' },
    { key: 'cat', label: 'Categoria', align: 'start', type: 'str' },
    { key: 'mod', label: 'Tipo', align: 'center', type: 'str' },
    { key: 'vq', label: 'Vlr Quarto', align: 'end', type: 'num' },
    { key: 'vc', label: 'Consumo', align: 'end', type: 'num' },
    { key: 'vt', label: 'Total', align: 'end', type: 'num' },
    { key: 'pag', label: 'Pagamento', align: 'center', type: 'str' }
];

function popularSelect(id, items, defLbl, prefix = '') {
    const sel = document.getElementById(id);
    const prev = sel.value;
    sel.innerHTML = `<option value="all">${defLbl}</option>`;
    (items || []).forEach(it => {
        const opt = document.createElement('option');
        opt.value = String(it);
        opt.textContent = prefix + it;
        sel.appendChild(opt);
    });
    if ([...sel.options].some(o => o.value === prev)) sel.value = prev;
}

function trocarAba(tab) {
    abaAtiva = tab;
    document.getElementById('tabBtnProdutos').classList.toggle('active', tab === 'produtos');
    document.getElementById('tabBtnLocacoes').classList.toggle('active', tab === 'locacoes');
    document.getElementById('paneProdutos').classList.toggle('d-none', tab !== 'produtos');
    document.getElementById('paneLocacoes').classList.toggle('d-none', tab !== 'locacoes');
    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    history.replaceState(null, '', url.toString());
}

function aplicarDadosProdutos(data) {
    vendasPeriodo = Array.isArray(data.vendas) ? data.vendas : [];
    document.getElementById('lblPeriodoAtivo').textContent = `${data.data_inicio_fmt} a ${data.data_fim_fmt}`;
    document.getElementById('inpDataInicio').value = data.data_inicio_iso;
    document.getElementById('inpDataFim').value = data.data_fim_iso;
    popularSelect('pSelCategoria', data.categorias, 'Todas as Categorias');
    renderProdutos();
}

function aplicarDadosLocacoes(data) {
    locacoesPeriodo = Array.isArray(data.locacoes) ? data.locacoes : [];
    document.getElementById('lblPeriodoAtivo').textContent = `${data.data_inicio_fmt} a ${data.data_fim_fmt}`;
    document.getElementById('inpDataInicio').value = data.data_inicio_iso;
    document.getElementById('inpDataFim').value = data.data_fim_iso;
    popularSelect('lSelSuite', data.suites, 'Todas', 'Suíte ');
    popularSelect('lSelCategoria', data.categorias, 'Todas');
    popularSelect('lSelCaixa', data.caixas, 'Todos', '#');
    renderLocacoes();
}

async function carregarPeriodo(period) {
    periodoAtual = period;
    document.querySelectorAll('#periodChips .period-chip').forEach(b => b.classList.toggle('active', b.dataset.period === period));
    const btn = document.getElementById('btnConsultar');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Buscando...';

    const base = { period };
    if (period === 'custom') {
        base.data_inicio = document.getElementById('inpDataInicio').value;
        base.data_fim = document.getElementById('inpDataFim').value;
    }

    try {
        // Carrega ambas as abas em paralelo via AJAX (troca de aba continua 0ms!)
        const [rProd, rLoc] = await Promise.all([
            fetch('Consultas.php?' + new URLSearchParams({ ajax: 'produtos', ...base })).then(r => r.json()),
            fetch('Consultas.php?' + new URLSearchParams({ ajax: 'locacoes', ...base })).then(r => r.json())
        ]);
        aplicarDadosProdutos(rProd);
        aplicarDadosLocacoes(rLoc);
    } catch (e) {
        alert('Erro ao carregar dados do período.');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-search me-1"></i> Consultar';
    }
}

// ==================== PRODUTOS ====================
function setModoProdutos(modo) {
    pModo = modo;
    document.getElementById('pBtnConsolidado').classList.toggle('active', modo === 'consolidado');
    document.getElementById('pBtnDetalhado').classList.toggle('active', modo === 'detalhado');
    pSort = modo === 'consolidado' ? { col: 'qtd', dir: 'desc' } : { col: 'ts', dir: 'desc' };
    renderProdutos();
}
function ordenarProdutos(colKey) {
    if (pSort.col === colKey) pSort.dir = pSort.dir === 'asc' ? 'desc' : 'asc';
    else {
        const meta = (pModo === 'consolidado' ? P_COLS_CONS : P_COLS_DET).find(c => c.key === colKey);
        pSort = { col: colKey, dir: (meta && meta.type === 'str') ? 'asc' : 'desc' };
    }
    renderProdutos();
}
function renderProdutos() {
    const busca = document.getElementById('pTxtBusca').value.trim().toLowerCase();
    const cat = document.getElementById('pSelCategoria').value;
    const orig = document.getElementById('pSelOrigem').value;

    const filtradas = vendasPeriodo.filter(v => {
        if (orig !== 'all' && v.orig !== orig) return false;
        if (cat !== 'all' && v.cat !== cat) return false;
        if (busca) {
            return v.desc.toLowerCase().includes(busca) || String(v.id).includes(busca) || v.cat.toLowerCase().includes(busca) || v.origLbl.toLowerCase().includes(busca);
        }
        return true;
    });

    let totalValor = 0, totalUn = 0, ultTs = 0, ultDt = '';
    filtradas.forEach(v => {
        totalValor += v.vTot; totalUn += v.qtd;
        if (v.ts > ultTs) { ultTs = v.ts; ultDt = v.dt; }
    });

    const cols = pModo === 'consolidado' ? P_COLS_CONS : P_COLS_DET;
    let rows = [];
    if (pModo === 'consolidado') {
        const map = new Map();
        filtradas.forEach(v => {
            let it = map.get(v.id);
            if (!it) { it = { id: v.id, desc: v.desc, cat: v.cat, qtd: 0, vendas: 0, vTot: 0, ultTs: 0, ultDt: '—', est: v.est }; map.set(v.id, it); }
            it.qtd += v.qtd; it.vendas += 1; it.vTot += v.vTot;
            if (v.ts > it.ultTs) { it.ultTs = v.ts; it.ultDt = v.dt; }
        });
        rows = Array.from(map.values()).map(it => ({ ...it, vUnit: it.qtd > 0 ? it.vTot / it.qtd : 0, pct: totalValor > 0 ? (it.vTot / totalValor) * 100 : 0 }));
        document.getElementById('pKpiItens').textContent = rows.length + (rows.length === 1 ? ' produto' : ' produtos');
        document.getElementById('pKpiItensSub').textContent = `${filtradas.length} lançamentos`;
        if (rows.length) {
            const top = [...rows].sort((a, b) => b.qtd - a.qtd)[0];
            if (busca && ultDt) {
                document.getElementById('pKpiDestaque').textContent = ultDt;
                document.getElementById('pKpiDestaqueSub').textContent = `Última venda • Top: ${top.desc}`;
            } else {
                document.getElementById('pKpiDestaque').textContent = top.desc;
                document.getElementById('pKpiDestaqueSub').textContent = `${top.qtd} un • ${fmtBRL(top.vTot)}`;
            }
        } else {
            document.getElementById('pKpiDestaque').textContent = '—';
            document.getElementById('pKpiDestaqueSub').textContent = 'Nenhuma venda no filtro';
        }
    } else {
        rows = [...filtradas];
        document.getElementById('pKpiItens').textContent = rows.length + (rows.length === 1 ? ' venda' : ' vendas');
        document.getElementById('pKpiItensSub').textContent = 'Histórico venda a venda';
        document.getElementById('pKpiDestaque').textContent = ultDt || '—';
        document.getElementById('pKpiDestaqueSub').textContent = ultDt ? 'Última venda no filtro' : 'Nenhuma venda no filtro';
    }

    const meta = cols.find(c => c.key === pSort.col) || cols[0];
    const mult = pSort.dir === 'asc' ? 1 : -1;
    rows.sort((a, b) => meta.type === 'str'
        ? String(a[meta.key] ?? '').localeCompare(String(b[meta.key] ?? ''), 'pt-BR', { sensitivity: 'base' }) * mult
        : ((Number(a[meta.key]) || 0) - (Number(b[meta.key]) || 0)) * mult);

    pLinhas = rows;
    document.getElementById('badgeCountProd').textContent = totalUn;
    document.getElementById('pKpiFat').textContent = fmtBRL(totalValor);
    document.getElementById('pKpiUn').textContent = `${totalUn} un`;
    document.getElementById('pLblResumo').textContent = `Exibindo ${rows.length} ${pModo === 'consolidado' ? 'produtos' : 'vendas'} • Total: ${fmtBRL(totalValor)} (${totalUn} un)`;

    document.getElementById('pThead').innerHTML = '<tr>' + cols.map(c => {
        const s = pSort.col === c.key;
        const ic = s ? (pSort.dir === 'asc' ? '▲' : '▼') : '⇅';
        return `<th class="text-${c.align} ${s ? 'sorted' : ''}" onclick="ordenarProdutos('${c.key}')">${c.label}<span class="sort-icon">${ic}</span></th>`;
    }).join('') + '</tr>';

    const tbody = document.getElementById('pTbody');
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="${cols.length}" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Nenhum produto vendido encontrado.</td></tr>`;
        return;
    }
    if (pModo === 'consolidado') {
        tbody.innerHTML = rows.map(r => {
            const eb = r.est <= 0 ? 'badge-soft-red' : (r.est <= 5 ? 'badge-soft-amber' : 'badge-soft-slate');
            return `<tr onclick="abrirHistoricoProduto(${r.id})">
                <td class="text-center text-muted fw-semibold">${r.id}</td>
                <td class="fw-bold">${escHtml(r.desc)}</td>
                <td><span class="badge rounded-pill badge-soft-slate">${escHtml(r.cat)}</span></td>
                <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${r.qtd}</span></td>
                <td class="text-center text-muted">${r.vendas}</td>
                <td class="text-end">${fmtBRL(r.vUnit)}</td>
                <td class="text-end fw-bold text-success">${fmtBRL(r.vTot)}</td>
                <td class="text-end text-muted">${fmtPct(r.pct)}</td>
                <td class="text-center text-nowrap">${escHtml(r.ultDt)}</td>
                <td class="text-center"><span class="badge rounded-pill ${eb}">${r.est}</span></td>
            </tr>`;
        }).join('');
    } else {
        tbody.innerHTML = rows.map(r => {
            const ob = r.orig === 'avulsa' ? 'badge-soft-purple' : 'badge-soft-slate';
            return `<tr onclick="abrirHistoricoProduto(${r.id})">
                <td class="text-center text-nowrap">${escHtml(r.dt)}</td>
                <td class="text-center text-muted fw-semibold">${r.id}</td>
                <td class="fw-bold">${escHtml(r.desc)}</td>
                <td class="text-muted">${escHtml(r.cat)}</td>
                <td class="text-center"><span class="badge rounded-pill ${ob}">${escHtml(r.origLbl)}</span></td>
                <td class="text-center text-muted">#${r.cx}</td>
                <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${r.qtd}</span></td>
                <td class="text-end">${fmtBRL(r.vUnit)}</td>
                <td class="text-end fw-bold text-success">${fmtBRL(r.vTot)}</td>
            </tr>`;
        }).join('');
    }
}

async function abrirHistoricoProduto(idProd) {
    if (!modalHist) modalHist = new bootstrap.Modal(document.getElementById('modalHistorico'));
    let qPer = 0, vPer = 0, nome = `Produto #${idProd}`;
    vendasPeriodo.forEach(v => { if (v.id === idProd) { qPer += v.qtd; vPer += v.vTot; nome = v.desc; } });
    document.getElementById('modProdTitulo').textContent = `#${idProd} — ${nome}`;
    document.getElementById('modProdSub').textContent = 'Buscando histórico completo...';
    document.getElementById('modProdPer').textContent = `${qPer} un`;
    document.getElementById('modProdRec').textContent = fmtBRL(vPer);
    document.getElementById('modProdUlt').textContent = '...';
    document.getElementById('modProdUltOrig').textContent = '';
    document.getElementById('modProdTbody').innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando...</td></tr>';
    modalHist.show();

    try {
        const data = await fetch(`Consultas.php?ajax=historico_produto&idproduto=${encodeURIComponent(idProd)}`).then(r => r.json());
        if (!data.ok) throw new Error();
        document.getElementById('modProdTitulo').textContent = `#${data.produto.id} — ${data.produto.desc}`;
        document.getElementById('modProdSub').textContent = `Categoria: ${data.produto.cat} • Estoque atual: ${data.produto.est} un • Preço: ${fmtBRL(data.produto.preco)}`;
        document.getElementById('modProdUlt').textContent = data.ultima_venda_geral;
        document.getElementById('modProdUltOrig').textContent = data.ultima_origem_geral;
        document.getElementById('modProdTbody').innerHTML = data.historico.length
            ? data.historico.map(h => `<tr><td class="text-nowrap">${escHtml(h.dt)}</td><td>${escHtml(h.orig)}</td><td class="text-center">#${h.cx}</td><td class="text-center fw-bold">${h.qtd}</td><td class="text-end">${fmtBRL(h.vUnit)}</td><td class="text-end fw-bold text-success">${fmtBRL(h.vTot)}</td></tr>`).join('')
            : '<tr><td colspan="6" class="text-center py-4 text-muted">Nenhuma venda registrada.</td></tr>';
    } catch (e) {
        document.getElementById('modProdTbody').innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">Erro ao carregar histórico.</td></tr>';
    }
}

// ==================== LOCAÇÕES ====================
function ordenarLocacoes(colKey) {
    if (lSort.col === colKey) lSort.dir = lSort.dir === 'asc' ? 'desc' : 'asc';
    else {
        const meta = L_COLS.find(c => c.key === colKey);
        lSort = { col: colKey, dir: (meta && meta.type === 'str') ? 'asc' : 'desc' };
    }
    renderLocacoes();
}
function limparFiltrosLocacoes() {
    document.getElementById('lTxtBusca').value = '';
    ['lSelSuite', 'lSelCategoria', 'lSelCaixa', 'lSelPagamento', 'lSelConsumo', 'lSelModalidade'].forEach(id => document.getElementById(id).value = 'all');
    renderLocacoes();
}
function renderLocacoes() {
    const busca = document.getElementById('lTxtBusca').value.trim().toLowerCase();
    const suite = document.getElementById('lSelSuite').value;
    const cat = document.getElementById('lSelCategoria').value;
    const cx = document.getElementById('lSelCaixa').value;
    const pag = document.getElementById('lSelPagamento').value;
    const cons = document.getElementById('lSelConsumo').value;
    const mod = document.getElementById('lSelModalidade').value;

    let rows = locacoesPeriodo.filter(l => {
        if (suite !== 'all' && String(l.q) !== suite) return false;
        if (cat !== 'all' && l.cat !== cat) return false;
        if (cx !== 'all' && String(l.cx) !== cx) return false;
        if (pag === 'pix' && l.pix <= 0.009) return false;
        if (pag === 'cartao' && l.car <= 0.009) return false;
        if (pag === 'dinheiro' && l.din <= 0.009) return false;
        if (pag === 'misto' && !l.misto) return false;
        if (cons === 'com' && l.vc <= 0.009) return false;
        if (cons === 'sem' && l.vc > 0.009) return false;
        if (mod !== 'all' && l.mod !== mod) return false;
        if (busca) {
            return String(l.id).includes(busca) || String(l.q).includes(busca) || String(l.cx).includes(busca)
                || l.cat.toLowerCase().includes(busca) || l.pag.toLowerCase().includes(busca) || l.mod.toLowerCase().includes(busca);
        }
        return true;
    });

    const meta = L_COLS.find(c => c.key === lSort.col) || L_COLS[2];
    const mult = lSort.dir === 'asc' ? 1 : -1;
    rows.sort((a, b) => meta.type === 'str'
        ? String(a[meta.key] ?? '').localeCompare(String(b[meta.key] ?? ''), 'pt-BR', { sensitivity: 'base' }) * mult
        : ((Number(a[meta.key]) || 0) - (Number(b[meta.key]) || 0)) * mult);

    lLinhas = rows;

    let sQ = 0, sC = 0, sPix = 0, sCar = 0, sDin = 0, pern = 0, cCons = 0, sDur = 0;
    rows.forEach(l => { sQ += l.vq; sC += l.vc; sPix += l.pix; sCar += l.car; sDin += l.din; if (l.mod === 'Pernoite') pern++; if (l.vc > 0.009) cCons++; sDur += l.dur; });
    const sTot = sQ + sC, qtd = rows.length;
    document.getElementById('badgeCountLoc').textContent = qtd;
    document.getElementById('lKpiQtd').textContent = qtd;
    document.getElementById('lKpiQtdSub').textContent = `${pern} pernoites • ${qtd - pern} períodos`;
    document.getElementById('lKpiTotal').textContent = fmtBRL(sTot);
    document.getElementById('lKpiTotalSub').textContent = `PIX ${Math.round(sPix)} • Cart ${Math.round(sCar)} • Din ${Math.round(sDin)}`;
    document.getElementById('lKpiQuartos').textContent = fmtBRL(sQ);
    document.getElementById('lKpiQuartosSub').textContent = `${(sTot > 0 ? sQ / sTot * 100 : 0).toFixed(1).replace('.', ',')}% do total`;
    document.getElementById('lKpiConsumo').textContent = fmtBRL(sC);
    document.getElementById('lKpiConsumoSub').textContent = `${(sTot > 0 ? sC / sTot * 100 : 0).toFixed(1).replace('.', ',')}% • ${Math.round(qtd > 0 ? cCons / qtd * 100 : 0)}% consumiram`;
    document.getElementById('lKpiTicket').textContent = fmtBRL(qtd > 0 ? sTot / qtd : 0);
    document.getElementById('lKpiTicketSub').textContent = `Permanência média: ${fmtDur(qtd > 0 ? Math.round(sDur / qtd) : 0)}`;
    document.getElementById('lLblResumo').textContent = `Exibindo ${qtd} locações • Total: ${fmtBRL(sTot)}`;

    document.getElementById('lThead').innerHTML = '<tr>' + L_COLS.map(c => {
        const s = lSort.col === c.key;
        const ic = s ? (lSort.dir === 'asc' ? '▲' : '▼') : '⇅';
        return `<th class="text-${c.align} ${s ? 'sorted' : ''}" onclick="ordenarLocacoes('${c.key}')">${c.label}<span class="sort-icon">${ic}</span></th>`;
    }).join('') + '</tr>';

    const tbody = document.getElementById('lTbody');
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="${L_COLS.length}" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Nenhuma locação encontrada.</td></tr>`;
        return;
    }
    tbody.innerHTML = rows.map(l => `
        <tr onclick="abrirDetalhesLocacao(${l.id})">
            <td class="text-center text-muted fw-semibold">${l.id}</td>
            <td class="text-center text-muted">#${l.cx}</td>
            <td class="text-center text-nowrap">${escHtml(l.ini)}</td>
            <td class="text-center text-nowrap">${escHtml(l.fim)}</td>
            <td class="text-center text-muted text-nowrap">${fmtDur(l.dur)}</td>
            <td class="text-center"><span class="badge rounded-pill badge-soft-blue px-2">${l.q}</span></td>
            <td>${escHtml(l.cat)}</td>
            <td class="text-center"><span class="badge rounded-pill ${l.mod === 'Pernoite' ? 'badge-soft-purple' : 'badge-soft-slate'}">${escHtml(l.mod)}</span></td>
            <td class="text-end">${fmtBRL(l.vq)}</td>
            <td class="text-end ${l.vc > 0.009 ? 'fw-semibold text-dark' : 'text-muted opacity-50'}">${fmtBRL(l.vc)}</td>
            <td class="text-end fw-bold text-success">${fmtBRL(l.vt)}</td>
            <td class="text-center small text-nowrap"><span class="badge rounded-pill badge-soft-green">${escHtml(l.pag)}</span></td>
        </tr>
    `).join('');
}

async function abrirDetalhesLocacao(idLoc) {
    if (!modalLoc) modalLoc = new bootstrap.Modal(document.getElementById('modalLocacao'));
    document.getElementById('modLocTitulo').textContent = `Locação #${idLoc}`;
    document.getElementById('modLocSub').textContent = 'Carregando...';
    document.getElementById('modLocBody').innerHTML = '<div class="text-center py-5 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Carregando...</div>';
    modalLoc.show();

    try {
        const data = await fetch(`Consultas.php?ajax=detalhes_locacao&idlocacao=${encodeURIComponent(idLoc)}`).then(r => r.json());
        if (!data.ok) throw new Error();
        const l = data.locacao;
        document.getElementById('modLocTitulo').textContent = `Locação #${l.id} — Suíte ${l.q} (${l.cat})`;
        document.getElementById('modLocSub').textContent = `Caixa #${l.cx} • ${l.ini} até ${l.fim} • Permanência: ${fmtDur(l.dur)} • ${l.pessoas} pessoa(s)`;

        let html = `
            <div class="row g-2 mb-3">
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--cyan);"><div class="kpi-label">Quarto</div><div class="kpi-value fs-5">${fmtBRL(l.vq)}</div></div></div>
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--purple);"><div class="kpi-label">Consumo</div><div class="kpi-value fs-5">${fmtBRL(l.vc)}</div></div></div>
                <div class="col-4"><div class="kpi-card" style="border-left-color: var(--emerald);"><div class="kpi-label">Total</div><div class="kpi-value fs-5 text-success">${fmtBRL(l.vt)}</div></div></div>
            </div>
            <div class="bg-white rounded-3 border p-3 mb-3 small">
                <div class="fw-bold text-muted text-uppercase mb-2" style="font-size:0.72rem;">Formas de Pagamento</div>
                <div class="d-flex flex-wrap gap-3">
                    <span><strong>PIX:</strong> ${fmtBRL(l.pix)}</span>
                    <span><strong>Cartão:</strong> ${fmtBRL(l.car)}</span>
                    <span><strong>Dinheiro:</strong> ${fmtBRL(l.din)}</span>
                </div>
            </div>`;
        if (data.justificativas && data.justificativas.length) {
            html += `<div class="alert alert-warning py-2 px-3 small mb-3"><strong>Descontos / Acréscimos:</strong><ul class="mb-0 mt-1">` +
                data.justificativas.map(j => `<li><strong>${escHtml(j.tipo)}</strong> (${fmtBRL(j.valor)}): ${escHtml(j.motivo)}</li>`).join('') + `</ul></div>`;
        }
        html += `<div class="bg-white rounded-3 border overflow-hidden"><div class="px-3 py-2 bg-light border-bottom small fw-bold text-muted">Produtos Consumidos (${data.itens.length})</div>`;
        html += !data.itens.length
            ? `<div class="text-center py-4 text-muted small">Nenhum produto consumido nesta locação.</div>`
            : `<div class="table-responsive"><table class="table table-sm table-striped mb-0 small"><thead class="table-light"><tr><th class="text-center">Cód</th><th>Produto</th><th class="text-center">Qtd</th><th class="text-end">Unit.</th><th class="text-end">Total</th></tr></thead><tbody>` +
              data.itens.map(it => `<tr><td class="text-center text-muted">${it.id}</td><td class="fw-semibold">${escHtml(it.desc)}</td><td class="text-center fw-bold">${it.qtd}</td><td class="text-end">${fmtBRL(it.vUnit)}</td><td class="text-end fw-bold text-success">${fmtBRL(it.vTot)}</td></tr>`).join('') +
              `</tbody></table></div>`;
        html += `</div>`;
        document.getElementById('modLocBody').innerHTML = html;
    } catch (e) {
        document.getElementById('modLocBody').innerHTML = '<div class="text-center py-4 text-danger">Erro ao carregar detalhes.</div>';
    }
}

function exportarCSVAtivo() {
    const esc = (v) => { const s = String(v ?? ''); return (s.includes(';') || s.includes('"') || s.includes('\n')) ? '"' + s.replace(/"/g, '""') + '"' : s; };
    if (abaAtiva === 'produtos') {
        if (!pLinhas.length) return alert('Nenhum dado para exportar.');
        const cols = pModo === 'consolidado' ? P_COLS_CONS : P_COLS_DET;
        const lines = [cols.map(c => esc(c.label)).join(';')];
        pLinhas.forEach(r => lines.push(cols.map(c => {
            if (c.key === 'ultTs') return esc(r.ultDt);
            if (c.key === 'ts') return esc(r.dt);
            if (['vUnit', 'vTot', 'pct'].includes(c.key)) return esc(Number(r[c.key] || 0).toFixed(2).replace('.', ','));
            return esc(r[c.key]);
        }).join(';')));
        baixarCSV(lines, `relatorio_produtos_${pModo}.csv`);
    } else {
        if (!lLinhas.length) return alert('Nenhum dado para exportar.');
        const lines = [L_COLS.map(c => esc(c.label)).join(';')];
        lLinhas.forEach(l => lines.push(L_COLS.map(c => {
            if (c.key === 'iniTs') return esc(l.ini);
            if (c.key === 'fimTs') return esc(l.fim);
            if (c.key === 'dur') return esc(fmtDur(l.dur));
            if (['vq', 'vc', 'vt'].includes(c.key)) return esc(Number(l[c.key] || 0).toFixed(2).replace('.', ','));
            return esc(l[c.key]);
        }).join(';')));
        baixarCSV(lines, 'relatorio_locacoes.csv');
    }
}
function baixarCSV(lines, filename) {
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = filename; a.click();
}

// Listeners
document.querySelectorAll('#periodChips .period-chip').forEach(b => b.addEventListener('click', () => carregarPeriodo(b.dataset.period)));
document.getElementById('pTxtBusca').addEventListener('input', renderProdutos);
document.getElementById('pSelCategoria').addEventListener('change', renderProdutos);
document.getElementById('pSelOrigem').addEventListener('change', renderProdutos);

document.getElementById('lTxtBusca').addEventListener('input', renderLocacoes);
['lSelSuite', 'lSelCategoria', 'lSelCaixa', 'lSelPagamento', 'lSelConsumo', 'lSelModalidade'].forEach(id => document.getElementById(id).addEventListener('change', renderLocacoes));

// Init
aplicarDadosProdutos(initProd);
aplicarDadosLocacoes(initLoc);
</script>
</body>
</html>
