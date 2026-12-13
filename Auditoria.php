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
verificarCargoUsuario(['admin']);

function calcularIntervaloAuditoria($period, $iniCustom, $fimCustom) {
    switch ($period) {
        case '7':
            return [date('Y-m-d', strtotime('-7 days')) . ' 00:00:00', date('Y-m-d') . ' 23:59:59'];
        case '15':
            return [date('Y-m-d', strtotime('-15 days')) . ' 00:00:00', date('Y-m-d') . ' 23:59:59'];
        case '30':
            return [date('Y-m-d', strtotime('-30 days')) . ' 00:00:00', date('Y-m-d') . ' 23:59:59'];
        case 'last_month':
            return [date('Y-m-01', strtotime('first day of last month')) . ' 00:00:00', date('Y-m-t', strtotime('last day of last month')) . ' 23:59:59'];
        case 'this_year':
            return [date('Y-01-01') . ' 00:00:00', date('Y-m-d') . ' 23:59:59'];
        case 'custom':
            $i = preg_match('/^\d{4}-\d{2}-\d{2}$/', $iniCustom) ? $iniCustom : date('Y-m-01');
            $f = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fimCustom) ? $fimCustom : date('Y-m-d');
            return [$i . ' 00:00:00', $f . ' 23:59:59'];
        case 'this_month':
        default:
            return [date('Y-m-01') . ' 00:00:00', date('Y-m-d') . ' 23:59:59'];
    }
}

function carregarDadosAuditoria($conexao, $period, $iniCustom, $fimCustom) {
    [$dataIni, $dataFim] = calcularIntervaloAuditoria($period, $iniCustom, $fimCustom);

    // 1. Verifica se tabela auditoria_eventos já existe nesta unidade
    $temTabelaAuditoria = false;
    $chk = @$conexao->query("SHOW TABLES LIKE 'auditoria_eventos'");
    if ($chk && $chk->num_rows > 0) {
        $temTabelaAuditoria = true;
    }

    // 2. Raio-X por Funcionário (baseado nos caixas do período)
    $operadores = [];
    $sqlCaixas = "
        SELECT
            c.id,
            COALESCE(NULLIF(TRIM(c.usuariofecha), ''), NULLIF(TRIM(c.usuarioabre), ''), 'Sem operador') AS operador,
            COALESCE(loc.qtd_loc, 0) AS qtd_loc,
            COALESCE(loc.faturado_loc, 0) AS faturado_loc,
            COALESCE(loc.consumo_loc, 0) AS consumo_loc,
            COALESCE(loc.quarto_loc, 0) AS quarto_loc,
            COALESCE(av.total_av, 0) AS total_av,
            COALESCE(just.qtd_desc, 0) AS qtd_desc,
            COALESCE(just.total_desc, 0) AS total_desc,
            COALESCE(just.total_acres, 0) AS total_acres,
            COALESCE(des.qtd_desist, 0) AS qtd_desist
        FROM caixa c
        LEFT JOIN (
            SELECT idcaixaatual,
                   COUNT(*) AS qtd_loc,
                   SUM(pagodinheiro + pagopix + pagocartao) AS faturado_loc,
                   SUM(valorconsumo) AS consumo_loc,
                   SUM(valorquarto) AS quarto_loc
            FROM registralocado
            GROUP BY idcaixaatual
        ) loc ON loc.idcaixaatual = c.id
        LEFT JOIN (
            SELECT idcaixa, SUM(valortotal) AS total_av
            FROM vendas_avulsas
            WHERE COALESCE(tipo, '') != 'adiantamento'
            GROUP BY idcaixa
        ) av ON av.idcaixa = c.id
        LEFT JOIN (
            SELECT r.idcaixaatual,
                   SUM(CASE WHEN j.tipo = 'desconto' THEN 1 ELSE 0 END) AS qtd_desc,
                   SUM(CASE WHEN j.tipo = 'desconto' THEN j.valor ELSE 0 END) AS total_desc,
                   SUM(CASE WHEN j.tipo = 'acrescimo' THEN j.valor ELSE 0 END) AS total_acres
            FROM justificativa j
            JOIN registralocado r ON r.idlocacao = j.idlocacao
            GROUP BY r.idcaixaatual
        ) just ON just.idcaixaatual = c.id
        LEFT JOIN (
            SELECT idcaixaatual, COUNT(*) AS qtd_desist
            FROM desistencia
            GROUP BY idcaixaatual
        ) des ON des.idcaixaatual = c.id
        WHERE c.horaabre >= ? AND c.horaabre <= ?
    ";
    $stmt = $conexao->prepare($sqlCaixas);
    if ($stmt) {
        $stmt->bind_param("ss", $dataIni, $dataFim);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $op = strtolower(trim($row['operador']));
            if (!isset($operadores[$op])) {
                $operadores[$op] = [
                    'operador' => $row['operador'],
                    'turnos' => 0,
                    'locacoes' => 0,
                    'faturamento' => 0.0,
                    'consumo' => 0.0,
                    'quartos' => 0.0,
                    'qtd_descontos' => 0,
                    'total_descontos' => 0.0,
                    'total_acrescimos' => 0.0,
                    'desistencias' => 0,
                    'alertas_altos' => 0,
                    'total_eventos' => 0
                ];
            }
            $operadores[$op]['turnos']++;
            $operadores[$op]['locacoes'] += (int)$row['qtd_loc'];
            $operadores[$op]['faturamento'] += (float)$row['faturado_loc'] + (float)$row['total_av'];
            $operadores[$op]['consumo'] += (float)$row['consumo_loc'] + (float)$row['total_av'];
            $operadores[$op]['quartos'] += (float)$row['quarto_loc'];
            $operadores[$op]['qtd_descontos'] += (int)$row['qtd_desc'];
            $operadores[$op]['total_descontos'] += (float)$row['total_desc'];
            $operadores[$op]['total_acrescimos'] += (float)$row['total_acres'];
            $operadores[$op]['desistencias'] += (int)($row['qtd_desist'] ?? 0);
        }
        $stmt->close();
    }

    // 3. Timeline de Eventos Críticos (auditoria_eventos + justificativas históricas)
    $eventos = [];
    if ($temTabelaAuditoria) {
        $stmtAud = $conexao->prepare("
            SELECT id, data_hora, usuario, id_caixa, tipo, severidade, numero_quarto, id_locacao, valor, detalhes
            FROM auditoria_eventos
            WHERE data_hora >= ? AND data_hora <= ?
            ORDER BY data_hora DESC
            LIMIT 300
        ");
        if ($stmtAud) {
            $stmtAud->bind_param("ss", $dataIni, $dataFim);
            $stmtAud->execute();
            $resAud = $stmtAud->get_result();
            while ($ev = $resAud->fetch_assoc()) {
                $opKey = strtolower(trim($ev['usuario'] ?: 'sistema'));
                if (isset($operadores[$opKey])) {
                    $operadores[$opKey]['total_eventos']++;
                    if (strtoupper($ev['severidade']) === 'ALTA') {
                        $operadores[$opKey]['alertas_altos']++;
                    }
                }
                $eventos[] = [
                    'origem' => 'auditoria',
                    'data_hora' => $ev['data_hora'],
                    'data_fmt' => $ev['data_hora'] ? date('d/m/Y H:i', strtotime($ev['data_hora'])) : '—',
                    'usuario' => $ev['usuario'] ?: 'sistema',
                    'tipo' => $ev['tipo'],
                    'severidade' => strtoupper($ev['severidade'] ?: 'INFO'),
                    'quarto' => $ev['numero_quarto'] ? (int)$ev['numero_quarto'] : null,
                    'id_locacao' => $ev['id_locacao'] ? (int)$ev['id_locacao'] : null,
                    'valor' => round((float)$ev['valor'], 2),
                    'detalhes' => $ev['detalhes'] ?: ''
                ];
            }
            $stmtAud->close();
        }
    }

    // Complementa com descontos/justificativas registrados na tabela justificativa (útil inclusive para unidades ainda sem auditoria_eventos)
    $sqlJust = "
        SELECT
            j.idlocacao,
            j.tipo,
            j.valor,
            j.justificativa,
            r.numquarto,
            COALESCE(r.horafim, r.horainicio) AS data_ref,
            COALESCE(NULLIF(TRIM(c.usuariofecha), ''), NULLIF(TRIM(c.usuarioabre), ''), 'Recepção') AS operador
        FROM justificativa j
        JOIN registralocado r ON r.idlocacao = j.idlocacao
        LEFT JOIN caixa c ON c.id = r.idcaixaatual
        WHERE COALESCE(r.horafim, r.horainicio) >= ? AND COALESCE(r.horafim, r.horainicio) <= ?
        ORDER BY data_ref DESC
        LIMIT 250
    ";
    $stmtJ = $conexao->prepare($sqlJust);
    if ($stmtJ) {
        $stmtJ->bind_param("ss", $dataIni, $dataFim);
        $stmtJ->execute();
        $resJ = $stmtJ->get_result();
        // Evita duplicar se o mesmo id_locacao + tipo já veio de auditoria_eventos
        $chavesExistentes = [];
        foreach ($eventos as $e) {
            if ($e['id_locacao'] && in_array($e['tipo'], ['DESCONTO_APLICADO', 'ACRESCIMO_APLICADO'], true)) {
                $chavesExistentes[$e['id_locacao'] . '|' . $e['tipo']] = true;
            }
        }
        while ($rj = $resJ->fetch_assoc()) {
            $ehDesc = strtolower((string)$rj['tipo']) === 'desconto';
            $tipoCode = $ehDesc ? 'DESCONTO_APLICADO' : 'ACRESCIMO_APLICADO';
            $chave = ((int)$rj['idlocacao']) . '|' . $tipoCode;
            if (isset($chavesExistentes[$chave])) continue;

            $val = (float)$rj['valor'];
            $sev = $ehDesc ? ($val >= 20 ? 'ALTA' : 'MEDIA') : 'INFO';
            $eventos[] = [
                'origem' => 'justificativa',
                'data_hora' => $rj['data_ref'],
                'data_fmt' => $rj['data_ref'] ? date('d/m/Y H:i', strtotime($rj['data_ref'])) : '—',
                'usuario' => $rj['operador'],
                'tipo' => $tipoCode,
                'severidade' => $sev,
                'quarto' => (int)$rj['numquarto'],
                'id_locacao' => (int)$rj['idlocacao'],
                'valor' => round($val, 2),
                'detalhes' => trim((string)$rj['justificativa']) ?: ($ehDesc ? 'Desconto concedido no fechamento' : 'Acréscimo lançado no fechamento')
            ];
        }
        $stmtJ->close();
    }

    // Complementa com desistências registradas na tabela `desistencia`
    $sqlDes = "
        SELECT
            d.numquarto,
            d.horainicio,
            d.horafim,
            d.motivo,
            COALESCE(NULLIF(TRIM(c.usuariofecha), ''), NULLIF(TRIM(c.usuarioabre), ''), 'Recepção') AS operador
        FROM desistencia d
        LEFT JOIN caixa c ON c.id = d.idcaixaatual
        WHERE COALESCE(d.horafim, d.horainicio) >= ? AND COALESCE(d.horafim, d.horainicio) <= ?
        ORDER BY COALESCE(d.horafim, d.horainicio) DESC
        LIMIT 200
    ";
    $stmtD = @$conexao->prepare($sqlDes);
    if ($stmtD) {
        $stmtD->bind_param("ss", $dataIni, $dataFim);
        $stmtD->execute();
        $resD = $stmtD->get_result();
        while ($rd = $resD->fetch_assoc()) {
            $tIni = !empty($rd['horainicio']) ? strtotime($rd['horainicio']) : 0;
            $tFim = !empty($rd['horafim']) ? strtotime($rd['horafim']) : $tIni;
            $minDur = ($tIni && $tFim >= $tIni) ? (int)round(($tFim - $tIni) / 60) : 0;
            $dataRef = $rd['horafim'] ?: $rd['horainicio'];
            $sev = $minDur >= 10 ? 'ALTA' : 'MEDIA';
            $motivo = trim((string)($rd['motivo'] ?? '')) ?: 'Motivo não informado';
            $eventos[] = [
                'origem' => 'desistencia',
                'data_hora' => $dataRef,
                'data_fmt' => $dataRef ? date('d/m/Y H:i', strtotime($dataRef)) : '—',
                'usuario' => $rd['operador'],
                'tipo' => 'DESISTENCIA',
                'severidade' => $sev,
                'quarto' => (int)$rd['numquarto'],
                'id_locacao' => null,
                'valor' => 0.0,
                'detalhes' => "Permaneceu {$minDur} min • Motivo: {$motivo}"
            ];
        }
        $stmtD->close();
    }

    usort($eventos, function ($a, $b) {
        return strcmp((string)$b['data_hora'], (string)$a['data_hora']);
    });

    // Calcula métricas derivadas por operador e ordena por faturamento DESC
    $listaOperadores = [];
    $totalDescontosGeral = 0.0;
    $totalFaturamentoGeral = 0.0;
    foreach ($operadores as $op) {
        $loc = max(1, $op['locacoes']);
        $fat = $op['faturamento'];
        $totalDescontosGeral += $op['total_descontos'];
        $totalFaturamentoGeral += $fat;
        $op['ticket_medio'] = $op['locacoes'] > 0 ? round($fat / $loc, 2) : 0.0;
        $op['media_consumo'] = $op['locacoes'] > 0 ? round($op['consumo'] / $loc, 2) : 0.0;
        $op['pct_desconto'] = $fat > 0 ? round(($op['total_descontos'] / $fat) * 100, 2) : 0.0;
        $op['faturamento'] = round($fat, 2);
        $op['consumo'] = round($op['consumo'], 2);
        $op['total_descontos'] = round($op['total_descontos'], 2);
        $listaOperadores[] = $op;
    }
    usort($listaOperadores, fn($a, $b) => $b['faturamento'] <=> $a['faturamento']);

    $qtdCriticos = count(array_filter($eventos, fn($e) => $e['severidade'] === 'ALTA'));
    $qtdPortaoManual = count(array_filter($eventos, fn($e) => in_array($e['tipo'], ['PORTAO_MANUAL_SEM_LOCACAO', 'PORTAO_MANUAL_LIMPEZA'], true)));
    $qtdDesistencias = array_sum(array_map(fn($o) => (int)($o['desistencias'] ?? 0), $listaOperadores));

    return [
        'period' => $period,
        'periodo_label' => date('d/m/Y', strtotime($dataIni)) . ' a ' . date('d/m/Y', strtotime($dataFim)),
        'tem_tabela_auditoria' => $temTabelaAuditoria,
        'resumo' => [
            'total_eventos' => count($eventos),
            'criticos' => $qtdCriticos,
            'portao_manual' => $qtdPortaoManual,
            'desistencias' => $qtdDesistencias,
            'total_descontos' => round($totalDescontosGeral, 2),
            'total_faturamento' => round($totalFaturamentoGeral, 2),
            'qtd_operadores' => count($listaOperadores)
        ],
        'operadores' => $listaOperadores,
        'eventos' => $eventos
    ];
}

$period = $_REQUEST['period'] ?? 'this_month';
$iniCustom = $_REQUEST['data_inicio'] ?? date('Y-m-01');
$fimCustom = $_REQUEST['data_fim'] ?? date('Y-m-d');

$payload = carregarDadosAuditoria($conexao, $period, $iniCustom, $fimCustom);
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
    <title>Auditoria & Raio-X - <?= htmlspecialchars(ucfirst($filial)) ?></title>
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
        .main-container { max-width: 1180px; margin: 0 auto; }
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
        .hero-tile-val { font-size: 1.35rem; font-weight: 800; margin-top: 3px; line-height: 1.2; }
        .filter-card, .tabs-wrap, .panel-card {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 16px;
            box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.12);
        }
        .filter-card { padding: 14px 16px; }
        .tabs-wrap { padding: 6px; }
        .tabs-wrap .nav-link {
            border-radius: 11px;
            font-weight: 700;
            font-size: 0.88rem;
            color: var(--text-muted);
            padding: 9px 14px;
        }
        .tabs-wrap .nav-link.active {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: #fff;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
        }
        .period-chip {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
            border-radius: 999px;
            padding: 6px 13px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .period-chip:hover { background: #e2e8f0; color: #0f172a; }
        .period-chip.active { background: #2563eb; border-color: #2563eb; color: #fff; }
        .table-modern th {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.45px;
            color: #64748b;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            padding: 10px 12px;
            white-space: nowrap;
        }
        .table-modern td { font-size: 0.85rem; padding: 10px 12px; vertical-align: middle; border-color: #f1f5f9; }
        .sev-badge {
            font-size: 0.68rem;
            font-weight: 800;
            padding: 3px 8px;
            border-radius: 999px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .sev-ALTA { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        .sev-MEDIA { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .sev-INFO { background: #dbeafe; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .op-avatar {
            width: 34px; height: 34px; border-radius: 10px;
            background: #e0e7ff; color: #3730a3;
            font-weight: 800; font-size: 0.85rem;
            display: inline-flex; align-items: center; justify-content: center;
            text-transform: uppercase; flex-shrink: 0;
        }
        @media (max-width: 576px) {
            .hero-box { padding: 16px; }
            .hero-tile-val { font-size: 1.15rem; }
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <!-- Hero -->
    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:38px;height:38px;background:rgba(239,68,68,0.22);color:#f87171;">
                    <i class="bi bi-shield-check fs-5"></i>
                </div>
                <div>
                    <h5 class="mb-0 fw-bold">Auditoria &amp; Raio-X por Funcionário</h5>
                    <div class="small text-white-50">
                        Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong>
                        <span class="mx-1">•</span>
                        <span id="lblPeriodo" class="text-white"><?= htmlspecialchars($payload['periodo_label']) ?></span>
                    </div>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnAtualizar" onclick="carregarAuditoria()">
                <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
            </button>
        </div>

        <div class="row g-2 g-md-3">
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Alertas Críticos</div>
                    <div class="hero-tile-val text-danger" id="kpiCriticos">0</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Total em Descontos</div>
                    <div class="hero-tile-val text-warning" id="kpiDescontos">R$ 0,00</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Desistências / Portão s/ Loc.</div>
                    <div class="hero-tile-val text-info" id="kpiPortaoExcl">0 / 0</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Operadores Ativos</div>
                    <div class="hero-tile-val text-white" id="kpiOperadores">0</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros de Período -->
    <div class="filter-card mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2" id="periodChips">
            <button type="button" class="period-chip <?= $period === '7' ? 'active' : '' ?>" data-period="7">7 dias</button>
            <button type="button" class="period-chip <?= $period === '15' ? 'active' : '' ?>" data-period="15">15 dias</button>
            <button type="button" class="period-chip <?= $period === '30' ? 'active' : '' ?>" data-period="30">30 dias</button>
            <button type="button" class="period-chip <?= $period === 'this_month' ? 'active' : '' ?>" data-period="this_month">Este Mês</button>
            <button type="button" class="period-chip <?= $period === 'last_month' ? 'active' : '' ?>" data-period="last_month">Mês Passado</button>
            <button type="button" class="period-chip <?= $period === 'this_year' ? 'active' : '' ?>" data-period="this_year">Este Ano</button>
            <button type="button" class="period-chip <?= $period === 'custom' ? 'active' : '' ?>" data-period="custom"><i class="bi bi-sliders me-1"></i>Personalizado</button>
        </div>

        <form id="formCustomPeriod" class="row g-2 align-items-end mt-2 pt-2 border-top <?= $period === 'custom' ? '' : 'd-none' ?>">
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">Início</label>
                <input type="date" id="data_inicio" class="form-control form-control-sm" value="<?= htmlspecialchars($iniCustom) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold text-muted mb-1">Fim</label>
                <input type="date" id="data_fim" class="form-control form-control-sm" value="<?= htmlspecialchars($fimCustom) ?>">
            </div>
            <div class="col-12 col-md-auto">
                <button type="submit" class="btn btn-sm btn-primary rounded-pill px-4 fw-semibold">Aplicar</button>
            </div>
        </form>
    </div>

    <!-- Abas: Raio-X por Funcionário | Eventos Críticos -->
    <div class="tabs-wrap mb-3">
        <ul class="nav nav-pills nav-fill gap-1" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-raiox" type="button" role="tab">
                    <i class="bi bi-people-fill me-1"></i>Raio-X por Funcionário
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-eventos" type="button" role="tab">
                    <i class="bi bi-exclamation-diamond-fill me-1"></i>Eventos Críticos &amp; Descontos <span class="badge bg-white bg-opacity-25 ms-1" id="badgeTotalEv">0</span>
                </button>
            </li>
        </ul>
    </div>

    <div class="tab-content" id="auditoriaArea" style="transition: opacity 0.2s ease;">
        <!-- Aba 1: Raio-X por Funcionário -->
        <div class="tab-pane fade show active" id="tab-raiox" role="tabpanel">
            <div class="panel-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table table-hover table-modern mb-0">
                        <thead>
                            <tr>
                                <th>Operador</th>
                                <th class="text-center">Turnos</th>
                                <th class="text-center">Locações</th>
                                <th class="text-end">Faturamento</th>
                                <th class="text-end">Consumo (Média)</th>
                                <th class="text-end">Ticket Médio</th>
                                <th class="text-end">Descontos (% Fat.)</th>
                                <th class="text-center">Desistências</th>
                                <th class="text-center">Alertas Altos</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyOperadores"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Aba 2: Eventos Críticos -->
        <div class="tab-pane fade" id="tab-eventos" role="tabpanel">
            <div class="panel-card p-3 mb-3">
                <div class="row g-2 align-items-center">
                    <div class="col-6 col-md-3">
                        <select id="filtroSev" class="form-select form-select-sm" onchange="renderizarEventos()">
                            <option value="">Todas severidades</option>
                            <option value="ALTA">Apenas Alta (Crítico)</option>
                            <option value="MEDIA">Apenas Média</option>
                            <option value="INFO">Apenas Info</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <select id="filtroTipo" class="form-select form-select-sm" onchange="renderizarEventos()">
                            <option value="">Todos os tipos</option>
                            <option value="DESISTENCIA">Desistência</option>
                            <option value="PORTAO_MANUAL_SEM_LOCACAO">Portão Manual (Livre / Manutenção)</option>
                            <option value="PORTAO_MANUAL_LIMPEZA">Portão Manual (Em Limpeza)</option>
                            <option value="QUARTO_MANUTENCAO">Quarto colocado em Manutenção</option>
                            <option value="LIBERACAO_QUARTO_RESERVADO">Liberação de Quarto Reservado</option>
                            <option value="EXCLUSAO_PRODUTO">Exclusão de Produto</option>
                            <option value="DESCONTO_APLICADO">Desconto Aplicado</option>
                            <option value="CANCELAMENTO_LOCACAO">Cancelamento de Locação</option>
                            <option value="TROCA_QUARTO">Troca de Quarto</option>
                            <option value="RECUPERACAO_LOCACAO">Recuperação de Locação Presa</option>
                            <option value="ACRESCIMO_APLICADO">Acréscimo Aplicado</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-5">
                        <input type="text" id="filtroBuscaEv" class="form-control form-control-sm" placeholder="Filtrar por operador, suíte ou detalhe..." oninput="renderizarEventos()">
                    </div>
                </div>
            </div>

            <div class="panel-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table table-hover table-modern mb-0">
                        <thead>
                            <tr>
                                <th>Data/Hora</th>
                                <th>Risco</th>
                                <th>Evento</th>
                                <th>Operador</th>
                                <th class="text-center">Suíte</th>
                                <th class="text-end">Valor</th>
                                <th>Detalhes</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyEventos"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="application/json" id="auditoria-json-data"><?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?></script>
<script>
let estado = JSON.parse(document.getElementById('auditoria-json-data').textContent);
let periodoAtual = estado.period || 'this_month';

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));

const LABELS_TIPO = {
    DESISTENCIA: 'Desistência',
    PORTAO_MANUAL_SEM_LOCACAO: 'Portão (Livre/Manutenção)',
    PORTAO_MANUAL_LIMPEZA: 'Portão (Em Limpeza)',
    QUARTO_MANUTENCAO: 'Colocado em Manutenção',
    LIBERACAO_QUARTO_RESERVADO: 'Liberação de Reservado',
    EXCLUSAO_PRODUTO: 'Exclusão de Produto',
    DESCONTO_APLICADO: 'Desconto Aplicado',
    ACRESCIMO_APLICADO: 'Acréscimo Aplicado',
    TROCA_QUARTO: 'Troca de Quarto',
    CANCELAMENTO_LOCACAO: 'Cancelamento Locação',
    RECUPERACAO_LOCACAO: 'Recuperação Locação',
    ESTORNO_ESTOQUE: 'Estorno Estoque'
};

function renderizarTudo() {
    const r = estado.resumo || {};
    document.getElementById('lblPeriodo').textContent = estado.periodo_label || '';
    document.getElementById('kpiCriticos').textContent = r.criticos ?? 0;
    document.getElementById('kpiDescontos').textContent = fmtBRL(r.total_descontos);
    document.getElementById('kpiPortaoExcl').textContent = `${r.desistencias ?? 0} / ${r.portao_manual ?? 0}`;
    document.getElementById('kpiOperadores').textContent = r.qtd_operadores ?? 0;
    document.getElementById('badgeTotalEv').textContent = r.total_eventos ?? 0;

    renderizarOperadores();
    renderizarEventos();
}

function renderizarOperadores() {
    const ops = estado.operadores || [];
    const tb = document.getElementById('tbodyOperadores');
    if (!ops.length) {
        tb.innerHTML = `<tr><td colspan="9" class="text-center text-muted py-4">Nenhum caixa encontrado neste período.</td></tr>`;
        return;
    }
    tb.innerHTML = ops.map(o => {
        const ini = (o.operador || '?').slice(0, 2).toUpperCase();
        const descClass = o.pct_desconto >= 3 ? 'text-danger fw-bold' : (o.total_descontos > 0 ? 'text-warning-emphasis fw-semibold' : 'text-muted');
        const desistBadge = (o.desistencias || 0) > 0
            ? `<span class="sev-badge ${o.desistencias >= 3 ? 'sev-ALTA' : 'sev-MEDIA'}">${o.desistencias}</span>`
            : `<span class="text-muted">0</span>`;
        const alertBadge = o.alertas_altos > 0
            ? `<span class="sev-badge sev-ALTA">${o.alertas_altos}</span>`
            : `<span class="badge bg-success-subtle text-success rounded-pill">0</span>`;

        return `
            <tr>
                <td>
                    <div class="d-flex align-items-center gap-2">
                        <span class="op-avatar">${esc(ini)}</span>
                        <span class="fw-bold">${esc(o.operador)}</span>
                    </div>
                </td>
                <td class="text-center">${o.turnos}</td>
                <td class="text-center fw-semibold">${o.locacoes}</td>
                <td class="text-end fw-bold text-primary text-nowrap">${fmtBRL(o.faturamento)}</td>
                <td class="text-end text-nowrap">
                    <div class="fw-semibold text-success">${fmtBRL(o.consumo)}</div>
                    <div class="small text-muted" style="font-size:0.72rem;">${fmtBRL(o.media_consumo)} / loc.</div>
                </td>
                <td class="text-end fw-semibold text-nowrap">${fmtBRL(o.ticket_medio)}</td>
                <td class="text-end text-nowrap">
                    <div class="${descClass}">${fmtBRL(o.total_descontos)}</div>
                    <div class="small text-muted" style="font-size:0.72rem;">${o.qtd_descontos}x (${o.pct_desconto.toFixed(1)}%)</div>
                </td>
                <td class="text-center">${desistBadge}</td>
                <td class="text-center">${alertBadge}</td>
            </tr>`;
    }).join('');
}

function renderizarEventos() {
    const sev = document.getElementById('filtroSev').value;
    const tipo = document.getElementById('filtroTipo').value;
    const q = (document.getElementById('filtroBuscaEv').value || '').toLowerCase().trim();

    const lista = (estado.eventos || []).filter(e => {
        if (sev && e.severidade !== sev) return false;
        if (tipo && e.tipo !== tipo) return false;
        if (q) {
            const hay = `${e.usuario} ${e.tipo} ${e.quarto || ''} ${e.detalhes}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    const tb = document.getElementById('tbodyEventos');
    if (!lista.length) {
        tb.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4">Nenhum evento encontrado com os filtros atuais.</td></tr>`;
        return;
    }

    tb.innerHTML = lista.map(e => `
        <tr>
            <td class="text-nowrap text-muted">${esc(e.data_fmt)}</td>
            <td><span class="sev-badge sev-${esc(e.severidade)}">${esc(e.severidade)}</span></td>
            <td class="fw-semibold text-nowrap">${esc(LABELS_TIPO[e.tipo] || e.tipo)}</td>
            <td><span class="badge bg-light text-dark border">${esc(e.usuario)}</span></td>
            <td class="text-center">${e.quarto ? `<span class="badge bg-primary-subtle text-primary">${e.quarto}</span>` : '—'}</td>
            <td class="text-end fw-bold text-nowrap">${e.valor > 0 ? fmtBRL(e.valor) : '—'}</td>
            <td class="small text-muted">${esc(e.detalhes)}</td>
        </tr>`).join('');
}

async function carregarAuditoria(novoPeriodo = null) {
    if (novoPeriodo) periodoAtual = novoPeriodo;
    const area = document.getElementById('auditoriaArea');
    const btn = document.getElementById('btnAtualizar');
    area.style.opacity = '0.45';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...';
    }
    const params = new URLSearchParams({ ajax: '1', period: periodoAtual });
    if (periodoAtual === 'custom') {
        params.set('data_inicio', document.getElementById('data_inicio').value);
        params.set('data_fim', document.getElementById('data_fim').value);
    }
    try {
        estado = await fetch('Auditoria.php?' + params.toString(), { credentials: 'same-origin' }).then(r => r.json());
        renderizarTudo();
    } catch (e) {
        console.error(e);
    } finally {
        area.style.opacity = '1';
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Atualizar';
        }
    }
}

document.querySelectorAll('#periodChips .period-chip').forEach(chip => {
    chip.addEventListener('click', () => {
        document.querySelectorAll('#periodChips .period-chip').forEach(c => c.classList.remove('active'));
        chip.classList.add('active');
        const p = chip.dataset.period;
        const customForm = document.getElementById('formCustomPeriod');
        if (p === 'custom') {
            periodoAtual = 'custom';
            customForm.classList.remove('d-none');
        } else {
            customForm.classList.add('d-none');
            carregarAuditoria(p);
        }
    });
});

document.getElementById('formCustomPeriod').addEventListener('submit', e => {
    e.preventDefault();
    carregarAuditoria('custom');
});

renderizarTudo();
</script>
</body>
</html>
