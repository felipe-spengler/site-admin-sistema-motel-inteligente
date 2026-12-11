<?php
date_default_timezone_set('America/Sao_Paulo');

function formatarData($data, $horaInicial = true) {
    $data = trim((string)$data);
    $hora = $horaInicial ? '00:00:00' : '23:59:59';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $data, $m)) {
        return sprintf('%04d-%02d-%02d %s', $m[1], $m[2], $m[3], $hora);
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $data, $m)) {
        return sprintf('%04d-%02d-%02d %s', $m[3], $m[2], $m[1], $hora);
    }
    return date('Y-m-d') . ' ' . $hora;
}

function obterIdCaixa($conexao, $dataInicio, $dataFim) {
    $stmt = $conexao->prepare("SELECT id FROM caixa WHERE horaabre >= ? AND horaabre <= ? ORDER BY horaabre DESC");
    if (!$stmt) return [];
    $stmt->bind_param("ss", $dataInicio, $dataFim);
    $stmt->execute();
    $result = $stmt->get_result();
    $idCaixas = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $idCaixas[] = (int)$row['id'];
        }
    }
    $stmt->close();
    return $idCaixas;
}

function calcularValorELocacoes($conexao, $idCaixas) {
    $resultados = array();
    $diasSemana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    foreach ($idCaixas as $idCaixa) {
        $idCaixa = (int)$idCaixa;
        $sqlValor = "SELECT * FROM caixa WHERE id = $idCaixa";
        $resultValor = $conexao->query($sqlValor);

        if ($resultValor && $resultValor->num_rows > 0) {
            $rowValor = $resultValor->fetch_assoc();
            $horaAbertura = $rowValor['horaabre'];
            $horaFechamento = $rowValor['horafecha'];
            $saldoAbre = (float)($rowValor['saldoabre'] ?? 0);
            $saldoFechaBanco = $rowValor['saldofecha'] !== null ? (float)$rowValor['saldofecha'] : null;

            $tsAbre = $horaAbertura ? strtotime($horaAbertura) : false;
            $dataAbre = $tsAbre ? date("d/m/Y", $tsAbre) : 'N/A';
            $diaSemana = $tsAbre ? $diasSemana[(int)date("w", $tsAbre)] : '';
            $horaAbreCurta = $tsAbre ? date("H:i", $tsAbre) : '--:--';
            $horaAbreFmt = $tsAbre ? date("d/m/Y H:i", $tsAbre) : 'N/A';

            $tsFecha = $horaFechamento ? strtotime($horaFechamento) : false;
            $horaFechaCurta = $tsFecha ? date("H:i", $tsFecha) : null;
            $horaFechaFmt = $tsFecha ? date("d/m/Y H:i", $tsFecha) : null;

            // 1. Locações e pagamentos das suítes
            $sqlLocacoes = "
                SELECT 
                    COUNT(*) AS total,
                    COALESCE(SUM(r.pagodinheiro), 0) AS somaDinheiro,
                    COALESCE(SUM(r.pagopix), 0) AS somaPix,
                    COALESCE(SUM(r.pagocartao), 0) AS somaCartao,
                    COALESCE(SUM(r.valorquarto), 0) AS somaQuarto,
                    COALESCE(SUM(r.valorconsumo), 0) AS somaConsumoSuites,
                    (SELECT COALESCE(SUM(vc.valorcredito), 0)
                     FROM valorcartao vc
                     JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao
                     WHERE r2.idcaixaatual = $idCaixa) AS somaCreditoLoc,
                    (SELECT COALESCE(SUM(vc.valordebito), 0)
                     FROM valorcartao vc
                     JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao
                     WHERE r2.idcaixaatual = $idCaixa) AS somaDebitoLoc
                FROM registralocado r
                WHERE r.idcaixaatual = $idCaixa
            ";
            $resultLocacoes = $conexao->query($sqlLocacoes);

            $totalLocacoes = 0;
            $dinheiroLoc = 0.0;
            $pixLoc = 0.0;
            $cartaoLoc = 0.0;
            $creditoLoc = 0.0;
            $debitoLoc = 0.0;
            $valorQuartos = 0.0;
            $valorConsumoSuites = 0.0;

            if ($resultLocacoes && $rowLoc = $resultLocacoes->fetch_assoc()) {
                $totalLocacoes = (int)$rowLoc['total'];
                $dinheiroLoc = (float)$rowLoc['somaDinheiro'];
                $pixLoc = (float)$rowLoc['somaPix'];
                $cartaoLoc = (float)$rowLoc['somaCartao'];
                $creditoLoc = (float)$rowLoc['somaCreditoLoc'];
                $debitoLoc = (float)$rowLoc['somaDebitoLoc'];
                $valorQuartos = (float)$rowLoc['somaQuarto'];
                $valorConsumoSuites = (float)$rowLoc['somaConsumoSuites'];

                $difCartao = $cartaoLoc - ($creditoLoc + $debitoLoc);
                if ($difCartao > 0.009) {
                    $creditoLoc += $difCartao;
                }
            }

            // 2. Descontos e Acréscimos
            $descontos = 0.0;
            $acrescimos = 0.0;
            $sqlJust = "
                SELECT j.tipo, COALESCE(SUM(j.valor), 0) AS total
                FROM justificativa j
                JOIN registralocado r ON j.idlocacao = r.idlocacao
                WHERE r.idcaixaatual = $idCaixa
                GROUP BY j.tipo
            ";
            $resJust = $conexao->query($sqlJust);
            if ($resJust) {
                while ($rowJ = $resJust->fetch_assoc()) {
                    if ($rowJ['tipo'] === 'desconto') {
                        $descontos += (float)$rowJ['total'];
                    } elseif ($rowJ['tipo'] === 'acrescimo') {
                        $acrescimos += (float)$rowJ['total'];
                    }
                }
            }

            // 3. Vendas Avulsas e Adiantamentos
            $avulsasTotal = 0.0;
            $avulsasDinheiro = 0.0;
            $avulsasPix = 0.0;
            $avulsasCredito = 0.0;
            $avulsasDebito = 0.0;
            $avulsasCartao = 0.0;
            $adiantamentosTotal = 0.0;

            $sqlAvulsas = "
                SELECT tipo, formapagamento, COALESCE(SUM(valortotal), 0) AS total
                FROM vendas_avulsas
                WHERE idcaixa = $idCaixa
                GROUP BY tipo, formapagamento
            ";
            $resAvulsas = $conexao->query($sqlAvulsas);
            if ($resAvulsas) {
                while ($rowAv = $resAvulsas->fetch_assoc()) {
                    $val = (float)$rowAv['total'];
                    $tipo = strtolower(trim($rowAv['tipo'] ?? ''));
                    $pgto = strtolower(trim($rowAv['formapagamento'] ?? ''));

                    if ($tipo === 'adiantamento') {
                        $adiantamentosTotal += $val;
                    } else {
                        $avulsasTotal += $val;
                        if ($pgto === 'dinheiro') {
                            $avulsasDinheiro += $val;
                        } elseif ($pgto === 'pix') {
                            $avulsasPix += $val;
                        } elseif ($pgto === 'debito') {
                            $avulsasDebito += $val;
                            $avulsasCartao += $val;
                        } else {
                            $avulsasCredito += $val;
                            $avulsasCartao += $val;
                        }
                    }
                }
            }

            // 4. Retiradas e Despesas
            $retiradasTotal = 0.0;
            $resRet = @$conexao->query("SELECT COALESCE(SUM(valor), 0) AS total FROM retiradas_caixa WHERE idcaixa = $idCaixa");
            if ($resRet && $rowRet = $resRet->fetch_assoc()) {
                $retiradasTotal = (float)$rowRet['total'];
            }

            $despesasCaixaTotal = 0.0;
            $resDesp = @$conexao->query("SELECT COALESCE(SUM(valor), 0) AS total FROM despesas WHERE idcaixa = $idCaixa AND status = 'pago'");
            if ($resDesp && $rowDesp = $resDesp->fetch_assoc()) {
                $despesasCaixaTotal = (float)$rowDesp['total'];
            }

            $totalDinheiro = $dinheiroLoc + $avulsasDinheiro;
            $totalPix = $pixLoc + $avulsasPix;
            $totalCredito = $creditoLoc + $avulsasCredito;
            $totalDebito = $debitoLoc + $avulsasDebito;
            $totalCartao = $cartaoLoc + $avulsasCartao;

            $valorFechamento = $totalDinheiro + $totalPix + $totalCartao;
            $ticketMedio = $totalLocacoes > 0 ? ($valorFechamento / $totalLocacoes) : 0.0;

            $resultados[] = array(
                'id_caixa' => $idCaixa,
                'valor_fechamento' => (float)$valorFechamento,
                'total_locacoes' => (int)$totalLocacoes,
                'data' => $dataAbre,
                'dia_semana' => $diaSemana,
                'hora_abre' => $horaAbertura,
                'hora_fecha' => $horaFechamento,
                'hora_abre_curta' => $horaAbreCurta,
                'hora_fecha_curta' => $horaFechaCurta,
                'hora_abre_fmt' => $horaAbreFmt,
                'hora_fecha_fmt' => $horaFechaFmt,
                'usuario_abre' => $rowValor['usuarioabre'] ?? '',
                'usuario_fecha' => $rowValor['usuariofecha'] ?? '',
                'saldo_abre' => $saldoAbre,
                'saldo_fecha_banco' => $saldoFechaBanco,
                'dinheiro' => $totalDinheiro,
                'pix' => $totalPix,
                'credito' => $totalCredito,
                'debito' => $totalDebito,
                'cartao_total' => $totalCartao,
                'valor_quartos' => $valorQuartos,
                'valor_consumo_suites' => $valorConsumoSuites,
                'valor_vendas_avulsas' => $avulsasTotal,
                'valor_consumo_total' => ($valorConsumoSuites + $avulsasTotal),
                'descontos' => $descontos,
                'acrescimos' => $acrescimos,
                'retiradas' => $retiradasTotal,
                'despesas_caixa' => $despesasCaixaTotal,
                'adiantamentos' => $adiantamentosTotal,
                'ticket_medio' => $ticketMedio
            );
        }
    }

    return $resultados;
}

function carregarLocacoes($conexao, $idCaixas) {
    $locacoes = [];
    foreach ($idCaixas as $idCaixa) {
        $locacoes[$idCaixa] = [];

        $consultaSQL = "SELECT rl.*, j.valor AS valor_justificativa, j.tipo 
                        FROM registralocado rl 
                        LEFT JOIN justificativa j ON rl.idlocacao = j.idlocacao 
                        WHERE rl.idcaixaatual = ? ORDER BY rl.horainicio";

        $statement = $conexao->prepare($consultaSQL);
        $statement->bind_param("i", $idCaixa);
        $statement->execute();
        $resultadoLocacoes = $statement->get_result();

        while ($row = $resultadoLocacoes->fetch_assoc()) {
            $acrescimo = $row['tipo'] === 'acrescimo' ? (float)$row['valor_justificativa'] : 0.00;
            $desconto = $row['tipo'] === 'desconto' ? (float)$row['valor_justificativa'] : 0.00;

            $valorQuarto = (float)$row['valorquarto'];
            $valorConsumo = (float)$row['valorconsumo'];
            $total = $valorQuarto + $valorConsumo + $acrescimo - $desconto;

            $locacoes[$idCaixa][] = [
                'horainicio' => $row['horainicio'],
                'horafim' => $row['horafim'],
                'numquarto' => "Quarto " . $row['numquarto'],
                'valorquarto' => $valorQuarto,
                'valorconsumo' => $valorConsumo,
                'desconto' => $desconto,
                'acrescimo' => $acrescimo,
                'total' => $total
            ];
        }
        $statement->close();

        $sqlAvulsas = "SELECT horario, descricao, quantidade, valortotal, formapagamento, tipo 
                       FROM vendas_avulsas 
                       WHERE idcaixa = ? ORDER BY horario";
        $stmtAvulsa = $conexao->prepare($sqlAvulsas);
        $stmtAvulsa->bind_param("i", $idCaixa);
        $stmtAvulsa->execute();
        $resAvulsas = $stmtAvulsa->get_result();

        while ($row = $resAvulsas->fetch_assoc()) {
            $tipoStr = "";
            if ($row['tipo'] === 'adiantamento') {
                $tipoStr = " (Adiantamento)";
            } elseif ($row['tipo'] === 'funcionario') {
                $tipoStr = " (Func)";
            }
            $pgtoBadge = !empty($row['formapagamento']) ? " [" . strtoupper($row['formapagamento']) . "]" : "";
            $locacoes[$idCaixa][] = [
                'horainicio' => $row['horario'],
                'horafim' => null,
                'numquarto' => "Venda Avulsa: " . $row['descricao'] . $tipoStr . $pgtoBadge,
                'valorquarto' => 0.00,
                'valorconsumo' => (float)$row['valortotal'],
                'desconto' => 0.00,
                'acrescimo' => 0.00,
                'total' => (float)$row['valortotal']
            ];
        }
        $stmtAvulsa->close();
    }
    return $locacoes;
}

function carregarProdutosVendidos($conexao, $idCaixas) {
    $produtosVendidos = [];
    foreach ($idCaixas as $idCaixa) {
        $produtosVendidos[$idCaixa] = [];

        $sqlLocacoes = "SELECT p.descricao AS produto, rv.quantidade, rv.valorunidade, rv.valortotal, rl.numquarto
                        FROM registravendido rv
                        JOIN produtos p ON rv.idproduto = p.idproduto
                        LEFT JOIN registralocado rl ON rv.idlocacao = rl.idlocacao
                        WHERE rv.idcaixaatual = ? 
                        ORDER BY p.descricao";
        $stmt = $conexao->prepare($sqlLocacoes);
        $stmt->bind_param("i", $idCaixa);
        $stmt->execute();
        $resLocacoes = $stmt->get_result();
        while ($row = $resLocacoes->fetch_assoc()) {
            $produtosVendidos[$idCaixa][] = [
                'descricao' => $row['produto'],
                'quantidade' => (int)$row['quantidade'],
                'valor_unitario' => (float)$row['valorunidade'],
                'valor_total' => (float)$row['valortotal'],
                'origem' => $row['numquarto'] ? "Quarto " . $row['numquarto'] : "Locação"
            ];
        }
        $stmt->close();

        $sqlAvulsas = "SELECT descricao, quantidade, valorunidade, valortotal, tipo 
                       FROM vendas_avulsas 
                       WHERE idcaixa = ? AND tipo != 'adiantamento'
                       ORDER BY id";
        $stmtAv = $conexao->prepare($sqlAvulsas);
        $stmtAv->bind_param("i", $idCaixa);
        $stmtAv->execute();
        $resAv = $stmtAv->get_result();
        while ($row = $resAv->fetch_assoc()) {
            $qtd = (int)$row['quantidade'];
            $valTot = (float)$row['valortotal'];
            $desc = $row['descricao'];
            $origem = "Venda Avulsa" . ($row['tipo'] === 'funcionario' ? " (Func)" : "");

            if ($qtd === 0 && !empty($produtosVendidos[$idCaixa])) {
                $lastIdx = count($produtosVendidos[$idCaixa]) - 1;
                if ($produtosVendidos[$idCaixa][$lastIdx]['descricao'] === $desc) {
                    $produtosVendidos[$idCaixa][$lastIdx]['valor_total'] += $valTot;
                    continue;
                }
            }

            if ($qtd <= 0) $qtd = 1;
            $valUnit = isset($row['valorunidade']) && (float)$row['valorunidade'] > 0 ? (float)$row['valorunidade'] : ($valTot / $qtd);

            $produtosVendidos[$idCaixa][] = [
                'descricao' => $desc,
                'quantidade' => $qtd,
                'valor_unitario' => $valUnit,
                'valor_total' => $valTot,
                'origem' => $origem
            ];
        }
        $stmtAv->close();
    }
    return $produtosVendidos;
}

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

$period = $_REQUEST['period'] ?? 'this_month';
$customIni = $_REQUEST['data_inicio'] ?? date('Y-m-01');
$customFim = $_REQUEST['data_fim'] ?? date('Y-m-d');

switch ($period) {
    case "7":
        $dataInicio = date('Y-m-d', strtotime('-7 days')) . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "15":
        $dataInicio = date('Y-m-d', strtotime('-15 days')) . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "30":
        $dataInicio = date('Y-m-d', strtotime('-30 days')) . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "last_month":
        $dataInicio = date('Y-m-01', strtotime('first day of last month')) . ' 00:00:00';
        $dataFim = date('Y-m-t', strtotime('last day of last month')) . ' 23:59:59';
        break;
    case "this_year":
        $dataInicio = date('Y-01-01') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "custom":
        $dataInicio = formatarData($customIni, true);
        $dataFim = formatarData($customFim, false);
        break;
    case "this_month":
    default:
        $period = 'this_month';
        $dataInicio = date('Y-m-01') . ' 00:00:00';
        $dataFim = date('Y-m-t') . ' 23:59:59';
        break;
}

$dadosGeraisPorCaixa = [];
if ($conexao === null) {
    $resultado = [];
    $locacoes = [];
    $produtosVendidos = [];
} else {
    $idCaixas = obterIdCaixa($conexao, $dataInicio, $dataFim);
    $resultado = calcularValorELocacoes($conexao, $idCaixas);
    foreach ($resultado as $r) {
        $dadosGeraisPorCaixa[$r['id_caixa']] = $r;
    }
    $locacoes = carregarLocacoes($conexao, $idCaixas);
    $produtosVendidos = carregarProdutosVendidos($conexao, $idCaixas);
    $conexao->close();
}

$totalPeriodo = 0.0;
$totalLocPeriodo = 0;
$totalDinPeriodo = 0.0;
$totalPixPeriodo = 0.0;
$totalCartaoPeriodo = 0.0;
foreach ($resultado as $r) {
    $totalPeriodo += $r['valor_fechamento'];
    $totalLocPeriodo += $r['total_locacoes'];
    $totalDinPeriodo += $r['dinheiro'];
    $totalPixPeriodo += $r['pix'];
    $totalCartaoPeriodo += $r['cartao_total'];
}
$ticketMedioPeriodo = $totalLocPeriodo > 0 ? ($totalPeriodo / $totalLocPeriodo) : 0.0;
$periodoLabel = date('d/m/Y', strtotime($dataInicio)) . ' a ' . date('d/m/Y', strtotime($dataFim));

$payload = [
    'period' => $period,
    'periodo_label' => $periodoLabel,
    'resumo' => [
        'total_periodo' => round($totalPeriodo, 2),
        'qtd_caixas' => count($resultado),
        'total_locacoes' => $totalLocPeriodo,
        'ticket_medio' => round($ticketMedioPeriodo, 2),
        'dinheiro' => round($totalDinPeriodo, 2),
        'pix' => round($totalPixPeriodo, 2),
        'cartao' => round($totalCartaoPeriodo, 2)
    ],
    'caixas' => $resultado,
    'dadosGeraisCaixa' => $dadosGeraisPorCaixa,
    'locacoes' => $locacoes,
    'produtosVendidos' => $produtosVendidos
];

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
    <title>Extrato Diário - <?= htmlspecialchars(ucfirst($filial)) ?></title>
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
        .filter-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            padding: 14px 16px;
            box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.12);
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
        .period-chip:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .period-chip.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
        }
        .shift-card {
            background: #ffffff;
            border: 1px solid var(--card-border);
            border-radius: 15px;
            padding: 15px 16px;
            height: 100%;
            cursor: pointer;
            transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
            box-shadow: 0 4px 14px -8px rgba(15, 23, 42, 0.12);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }
        .shift-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 3.5px;
            background: #2563eb;
        }
        .shift-card.aberto::before {
            background: #10b981;
        }
        .shift-card:hover {
            transform: translateY(-3px);
            border-color: #93c5fd;
            box-shadow: 0 12px 24px -10px rgba(37, 99, 235, 0.22);
        }
        .shift-total {
            font-size: 1.42rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.15;
        }
        .pay-pill {
            font-size: 0.7rem;
            font-weight: 600;
            padding: 3px 7px;
            border-radius: 7px;
            background: #f1f5f9;
            color: #475569;
            white-space: nowrap;
        }
        .shift-meta {
            font-size: 0.78rem;
            color: #64748b;
            border-top: 1px solid #f1f5f9;
            padding-top: 9px;
            margin-top: 10px;
        }
        .geral-card {
            border: 1px solid #e2e8f0;
            border-radius: 13px;
            background: #ffffff;
            overflow: hidden;
        }
        .geral-list-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.62rem 1rem;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.89rem;
            gap: 8px;
        }
        .geral-list-item:last-child { border-bottom: none; }
        .modal-header-dark {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            border-bottom: none;
        }
        .modal-tab-btn {
            border: 1px solid rgba(255,255,255,0.22);
            color: #cbd5e1;
            background: rgba(255,255,255,0.06);
            font-weight: 600;
            font-size: 0.8rem;
            border-radius: 999px !important;
            padding: 5px 12px;
        }
        .modal-tab-btn:hover { color: #fff; background: rgba(255,255,255,0.14); }
        .modal-tab-btn.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #fff;
        }
        @media (max-width: 576px) {
            .hero-box { padding: 16px; border-radius: 15px; }
            .hero-tile { padding: 11px 12px; }
            .hero-tile-val { font-size: 1.15rem; }
            .shift-card { padding: 13px 14px; }
            .shift-total { font-size: 1.25rem; }
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <!-- Hero Resumo do Período -->
    <div class="hero-box mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom" style="border-color: rgba(255,255,255,0.12) !important;">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width:38px;height:38px;background:rgba(59,130,246,0.2);color:#60a5fa;">
                    <i class="bi bi-calendar3-week fs-5"></i>
                </div>
                <div>
                    <h5 class="mb-0 fw-bold">Extrato Diário</h5>
                    <div class="small text-white-50">
                        Filial <strong class="text-white text-uppercase"><?= htmlspecialchars($filial) ?></strong>
                        <span class="mx-1">•</span>
                        <span id="lblPeriodo" class="text-white"><?= htmlspecialchars($periodoLabel) ?></span>
                    </div>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" id="btnRecarregar" onclick="carregarExtrato()">
                <i class="bi bi-arrow-clockwise me-1"></i> Atualizar
            </button>
        </div>

        <div class="row g-2 g-md-3">
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Faturado no Período</div>
                    <div class="hero-tile-val text-success" id="kpiTotalPeriodo">R$ <?= number_format($totalPeriodo, 2, ',', '.') ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Caixas / Turnos</div>
                    <div class="hero-tile-val text-white" id="kpiQtdCaixas"><?= count($resultado) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Hospedagens</div>
                    <div class="hero-tile-val text-info" id="kpiTotalLoc"><?= $totalLocPeriodo ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="hero-tile">
                    <div class="hero-tile-label">Ticket Médio</div>
                    <div class="hero-tile-val text-white" id="kpiTicketMedio">R$ <?= number_format($ticketMedioPeriodo, 2, ',', '.') ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Barra de Filtros Instantâneos (AJAX) -->
    <div class="filter-card mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2" id="periodChips">
            <button type="button" class="period-chip <?= $period === '7' ? 'active' : '' ?>" data-period="7">7 dias</button>
            <button type="button" class="period-chip <?= $period === '15' ? 'active' : '' ?>" data-period="15">15 dias</button>
            <button type="button" class="period-chip <?= $period === '30' ? 'active' : '' ?>" data-period="30">30 dias</button>
            <button type="button" class="period-chip <?= $period === 'this_month' ? 'active' : '' ?>" data-period="this_month">Este Mês</button>
            <button type="button" class="period-chip <?= $period === 'last_month' ? 'active' : '' ?>" data-period="last_month">Mês Passado</button>
            <button type="button" class="period-chip <?= $period === 'this_year' ? 'active' : '' ?>" data-period="this_year">Este Ano</button>
            <button type="button" class="period-chip <?= $period === 'custom' ? 'active' : '' ?>" data-period="custom">
                <i class="bi bi-sliders me-1"></i>Personalizado
            </button>
        </div>

        <form id="formCustomPeriod" class="row g-2 align-items-end mt-2 pt-2 border-top <?= $period === 'custom' ? '' : 'd-none' ?>">
            <div class="col-6 col-md-3">
                <label for="data_inicio" class="form-label small fw-semibold text-muted mb-1">Data Início</label>
                <input type="date" id="data_inicio" name="data_inicio" class="form-control form-control-sm" value="<?= htmlspecialchars(preg_match('/^\d{4}-\d{2}-\d{2}$/', $customIni) ? $customIni : date('Y-m-01')) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label for="data_fim" class="form-label small fw-semibold text-muted mb-1">Data Fim</label>
                <input type="date" id="data_fim" name="data_fim" class="form-control form-control-sm" value="<?= htmlspecialchars(preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFim) ? $customFim : date('Y-m-d')) ?>">
            </div>
            <div class="col-12 col-md-auto">
                <button type="submit" class="btn btn-sm btn-primary rounded-pill px-4 fw-semibold">
                    <i class="bi bi-funnel-fill me-1"></i> Aplicar Período
                </button>
            </div>
        </form>
    </div>

    <!-- Grade de Caixas / Turnos -->
    <div class="row g-3" id="painelConteudo" style="transition: opacity 0.2s ease;"></div>

</div>

<!-- Modal Detalhes do Caixa (3 Abas: Geral, Locações, Produtos) -->
<div class="modal fade" id="locacoesModal" tabindex="-1" aria-labelledby="locacoesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header modal-header-dark d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
                <div>
                    <h5 class="modal-title mb-0 fw-bold" id="locacoesModalLabel">
                        <i class="bi bi-receipt-cutoff text-info me-2"></i><span id="modalData"></span>
                    </h5>
                </div>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <div class="d-flex gap-1" role="group" aria-label="Visualização">
                        <button type="button" class="btn btn-sm modal-tab-btn active" id="btnVerGeral" onclick="alternarVisualizacao('geral')">
                            <i class="bi bi-card-list me-1"></i>Geral
                        </button>
                        <button type="button" class="btn btn-sm modal-tab-btn" id="btnVerLocacoes" onclick="alternarVisualizacao('locacoes')">
                            <i class="bi bi-door-open me-1"></i>Locações
                        </button>
                        <button type="button" class="btn btn-sm modal-tab-btn" id="btnVerProdutos" onclick="alternarVisualizacao('produtos')">
                            <i class="bi bi-box-seam me-1"></i>Produtos
                        </button>
                    </div>
                    <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
            </div>
            <div class="modal-body p-0 bg-light">
                <div id="painelGeralContainer" class="p-3"></div>

                <div class="table-responsive d-none bg-white" id="tabelaLocacoesContainer">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Início</th>
                                <th>Fim</th>
                                <th>Quarto / Item</th>
                                <th class="text-end">Quarto</th>
                                <th class="text-end">Consumo</th>
                                <th class="text-end">Desc.</th>
                                <th class="text-end">Acrés.</th>
                                <th class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody id="modalLocacoesBody"></tbody>
                    </table>
                </div>

                <div class="table-responsive d-none bg-white" id="tabelaProdutosContainer">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Produto</th>
                                <th class="text-center">Qtd</th>
                                <th class="text-end">Unitário</th>
                                <th class="text-end">Total</th>
                                <th>Origem</th>
                            </tr>
                        </thead>
                        <tbody id="modalProdutosBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-white border-top">
                <button type="button" class="btn btn-sm btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<?php include 'menu.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="application/json" id="extrato-json-data"><?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?></script>
<script>
let estado = JSON.parse(document.getElementById('extrato-json-data').textContent);
let periodoAtual = estado.period || 'this_month';

const fmtBRL = (v) => (Number(v) || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));
}

function dataSemAno(data) {
    if (!data) return '—';
    const iso = String(data).replace(' ', 'T');
    const d = new Date(iso);
    if (isNaN(d.getTime())) return data;
    const dd = String(d.getDate()).padStart(2, '0');
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const hh = String(d.getHours()).padStart(2, '0');
    const mi = String(d.getMinutes()).padStart(2, '0');
    return `${dd}/${mm} ${hh}:${mi}`;
}

function renderizarListaCaixas() {
    const r = estado.resumo || {};
    document.getElementById('lblPeriodo').textContent = estado.periodo_label || '';
    document.getElementById('kpiTotalPeriodo').textContent = fmtBRL(r.total_periodo);
    document.getElementById('kpiQtdCaixas').textContent = r.qtd_caixas ?? 0;
    document.getElementById('kpiTotalLoc').textContent = r.total_locacoes ?? 0;
    document.getElementById('kpiTicketMedio').textContent = fmtBRL(r.ticket_medio);

    const painel = document.getElementById('painelConteudo');
    const caixas = estado.caixas || [];

    if (!caixas.length) {
        painel.innerHTML = `
            <div class="col-12">
                <div class="bg-white border rounded-4 p-5 text-center text-muted">
                    <i class="bi bi-calendar-x fs-1 d-block mb-2 opacity-50"></i>
                    <div class="fw-semibold">Nenhum caixa encontrado neste período.</div>
                    <div class="small mt-1">Selecione outro intervalo de datas acima.</div>
                </div>
            </div>`;
        return;
    }

    painel.innerHTML = caixas.map(c => {
        const aberto = !c.hora_fecha;
        const badgeStatus = aberto
            ? `<span class="badge rounded-pill bg-success-subtle text-success border border-success-subtle">Aberto</span>`
            : `<span class="badge rounded-pill bg-light text-secondary border">Fechado</span>`;

        const fechaHtml = aberto
            ? `<span class="text-success fw-semibold">Em andamento</span>`
            : `<strong class="text-dark">${escHtml(c.hora_fecha_curta)}</strong> <span class="text-muted">(${escHtml(c.usuario_fecha || 'N/A')})</span>`;

        return `
            <div class="col-12 col-sm-6 col-lg-4">
                <div class="shift-card ${aberto ? 'aberto' : ''}" onclick="exibirLocacoesNoModal(${c.id_caixa})">
                    <div>
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                            <div class="d-flex align-items-center gap-2">
                                <span class="fw-bold text-primary">${escHtml(c.data)}</span>
                                ${c.dia_semana ? `<span class="badge bg-primary-subtle text-primary rounded-pill">${escHtml(c.dia_semana)}</span>` : ''}
                            </div>
                            ${badgeStatus}
                        </div>

                        <div class="d-flex justify-content-between align-items-baseline gap-2 mb-2">
                            <div class="shift-total">${fmtBRL(c.valor_fechamento)}</div>
                            <span class="badge rounded-pill bg-light text-dark border fw-semibold">
                                <i class="bi bi-door-closed me-1 text-primary"></i>${c.total_locacoes} loc.
                            </span>
                        </div>

                        <div class="d-flex flex-wrap gap-1">
                            <span class="pay-pill"><i class="bi bi-cash text-success me-1"></i>${fmtBRL(c.dinheiro)}</span>
                            <span class="pay-pill"><i class="bi bi-qr-code text-info me-1"></i>${fmtBRL(c.pix)}</span>
                            <span class="pay-pill"><i class="bi bi-credit-card text-primary me-1"></i>${fmtBRL(c.cartao_total)}</span>
                        </div>
                    </div>

                    <div class="shift-meta">
                        <div class="d-flex justify-content-between mb-1">
                            <span>Abertura</span>
                            <span><strong class="text-dark">${escHtml(c.hora_abre_curta)}</strong> <span class="text-muted">(${escHtml(c.usuario_abre || 'N/A')})</span></span>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span>Fechamento</span>
                            <span>${fechaHtml}</span>
                        </div>
                    </div>
                </div>
            </div>`;
    }).join('');
}

async function carregarExtrato(novoPeriodo = null) {
    if (novoPeriodo) periodoAtual = novoPeriodo;

    const painel = document.getElementById('painelConteudo');
    const btn = document.getElementById('btnRecarregar');
    painel.style.opacity = '0.45';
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
        const resp = await fetch('ExtratoDiario.php?' + params.toString(), { credentials: 'same-origin' });
        estado = await resp.json();
        renderizarListaCaixas();
    } catch (e) {
        console.error(e);
    } finally {
        painel.style.opacity = '1';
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
            carregarExtrato(p);
        }
    });
});

document.getElementById('formCustomPeriod').addEventListener('submit', (e) => {
    e.preventDefault();
    carregarExtrato('custom');
});

function renderizarAbaGeral(info) {
    if (!info) {
        return `<div class="alert alert-secondary m-0">Dados gerais deste caixa não encontrados.</div>`;
    }

    const statusBadge = info.hora_fecha_fmt
        ? `<span class="badge bg-secondary rounded-pill">Fechado</span>`
        : `<span class="badge bg-success rounded-pill">Caixa Aberto</span>`;

    const fechamentoTexto = info.hora_fecha_fmt
        ? `${escHtml(info.hora_fecha_fmt)} <span class="text-muted">(${escHtml(info.usuario_fecha || 'N/A')})</span>`
        : `<span class="text-success fw-semibold">Em andamento</span>`;

    return `
        <div class="rounded-4 text-white p-3 mb-3 shadow-sm" style="background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-center text-center text-md-start gap-2">
                <div>
                    <div class="small text-white-50 text-uppercase fw-semibold">Faturamento Total do Turno</div>
                    <div class="fs-2 fw-bold">${fmtBRL(info.valor_fechamento)}</div>
                </div>
                <div class="text-md-end">
                    <div>${statusBadge}</div>
                    <div class="small text-white-50 mt-1">
                        Hospedagens: <strong class="text-white">${info.total_locacoes}</strong>
                        • Ticket Médio: <strong class="text-white">${fmtBRL(info.ticket_medio)}</strong>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <div class="geral-card shadow-sm mb-3">
                    <div class="px-3 py-2 bg-white fw-bold border-bottom small text-uppercase text-muted">
                        <i class="bi bi-clock-history text-primary me-1"></i> Abertura e Fechamento
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Abertura</span>
                        <span><strong>${escHtml(info.hora_abre_fmt)}</strong> <span class="text-secondary">(${escHtml(info.usuario_abre || 'N/A')})</span></span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Fechamento</span>
                        <span><strong>${fechamentoTexto}</strong></span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Saldo Inicial (Troco)</span>
                        <span class="fw-semibold">${fmtBRL(info.saldo_abre)}</span>
                    </div>
                </div>

                <div class="geral-card shadow-sm">
                    <div class="px-3 py-2 bg-white fw-bold border-bottom small text-uppercase text-muted">
                        <i class="bi bi-receipt text-primary me-1"></i> Origem das Receitas e Ajustes
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Hospedagens (Suítes)</span>
                        <span class="fw-semibold">${fmtBRL(info.valor_quartos)}</span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Consumo nas Suítes</span>
                        <span class="fw-semibold">${fmtBRL(info.valor_consumo_suites)}</span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Vendas Avulsas</span>
                        <span class="fw-semibold">${fmtBRL(info.valor_vendas_avulsas)}</span>
                    </div>
                    <div class="geral-list-item bg-light">
                        <strong>Consumo Total</strong>
                        <strong>${fmtBRL(info.valor_consumo_total)}</strong>
                    </div>
                    <div class="geral-list-item text-danger">
                        <span>Descontos (-)</span>
                        <strong>- ${fmtBRL(info.descontos)}</strong>
                    </div>
                    <div class="geral-list-item text-success">
                        <span>Acréscimos (+)</span>
                        <strong>+ ${fmtBRL(info.acrescimos)}</strong>
                    </div>
                </div>
            </div>

            <div class="col-12 col-lg-6">
                <div class="geral-card shadow-sm mb-3">
                    <div class="px-3 py-2 bg-white fw-bold border-bottom small text-uppercase text-muted">
                        <i class="bi bi-wallet2 text-success me-1"></i> Entradas por Forma de Pagamento
                    </div>
                    <div class="geral-list-item">
                        <span><i class="bi bi-cash-stack text-success me-2"></i><strong>Dinheiro</strong></span>
                        <span class="fw-bold text-dark">${fmtBRL(info.dinheiro)}</span>
                    </div>
                    <div class="geral-list-item">
                        <span><i class="bi bi-qr-code text-info me-2"></i><strong>Pix</strong></span>
                        <span class="fw-bold text-dark">${fmtBRL(info.pix)}</span>
                    </div>
                    <div class="geral-list-item bg-light">
                        <span><i class="bi bi-credit-card-2-front text-primary me-2"></i><strong>Cartão (Total)</strong></span>
                        <span class="fw-bold text-primary">${fmtBRL(info.cartao_total)}</span>
                    </div>
                    <div class="geral-list-item ps-4">
                        <span class="text-muted">• Crédito</span>
                        <span class="fw-semibold">${fmtBRL(info.credito)}</span>
                    </div>
                    <div class="geral-list-item ps-4">
                        <span class="text-muted">• Débito</span>
                        <span class="fw-semibold">${fmtBRL(info.debito)}</span>
                    </div>
                </div>

                <div class="geral-card shadow-sm">
                    <div class="px-3 py-2 bg-white fw-bold border-bottom small text-uppercase text-muted">
                        <i class="bi bi-arrow-left-right text-warning me-1"></i> Outras Movimentações
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Retiradas / Sangrias (-)</span>
                        <span class="fw-semibold text-danger">- ${fmtBRL(info.retiradas)}</span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Despesas Pagas no Caixa (-)</span>
                        <span class="fw-semibold text-danger">- ${fmtBRL(info.despesas_caixa)}</span>
                    </div>
                    <div class="geral-list-item">
                        <span class="text-muted">Adiantamentos de Funcionários</span>
                        <span class="fw-semibold text-primary">${fmtBRL(info.adiantamentos)}</span>
                    </div>
                </div>
            </div>
        </div>
    `;
}

function exibirLocacoesNoModal(idCaixa) {
    const info = (estado.dadosGeraisCaixa || {})[idCaixa];
    const listaLoc = (estado.locacoes || {})[idCaixa] || [];
    const listaProd = (estado.produtosVendidos || {})[idCaixa] || [];

    document.getElementById('modalData').textContent = info
        ? `${info.data}${info.dia_semana ? ' (' + info.dia_semana + ')' : ''}`
        : `Caixa`;

    document.getElementById('painelGeralContainer').innerHTML = renderizarAbaGeral(info);

    const tabelaBody = document.getElementById('modalLocacoesBody');
    if (listaLoc.length > 0) {
        tabelaBody.innerHTML = listaLoc.map(l => `
            <tr>
                <td class="text-nowrap">${escHtml(dataSemAno(l.horainicio))}</td>
                <td class="text-nowrap">${l.horafim ? escHtml(dataSemAno(l.horafim)) : '—'}</td>
                <td class="fw-medium">${escHtml(l.numquarto)}</td>
                <td class="text-end">${fmtBRL(l.valorquarto)}</td>
                <td class="text-end">${fmtBRL(l.valorconsumo)}</td>
                <td class="text-end text-danger">${l.desconto > 0 ? '-' + fmtBRL(l.desconto) : '—'}</td>
                <td class="text-end text-success">${l.acrescimo > 0 ? '+' + fmtBRL(l.acrescimo) : '—'}</td>
                <td class="text-end fw-bold">${fmtBRL(l.total)}</td>
            </tr>`).join('');
    } else {
        tabelaBody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">Nenhuma locação encontrada neste turno.</td></tr>`;
    }

    const tabelaProdBody = document.getElementById('modalProdutosBody');
    if (listaProd.length > 0) {
        tabelaProdBody.innerHTML = listaProd.map(p => `
            <tr>
                <td class="fw-medium">${escHtml(p.descricao)}</td>
                <td class="text-center"><span class="badge bg-primary-subtle text-primary rounded-pill">${p.quantidade}</span></td>
                <td class="text-end">${fmtBRL(p.valor_unitario)}</td>
                <td class="text-end fw-bold">${fmtBRL(p.valor_total)}</td>
                <td><span class="badge bg-light text-secondary border">${escHtml(p.origem)}</span></td>
            </tr>`).join('');
    } else {
        tabelaProdBody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">Nenhum produto vendido neste turno.</td></tr>`;
    }

    alternarVisualizacao('geral');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('locacoesModal')).show();
}

function alternarVisualizacao(tipo) {
    document.getElementById('painelGeralContainer').classList.toggle('d-none', tipo !== 'geral');
    document.getElementById('tabelaLocacoesContainer').classList.toggle('d-none', tipo !== 'locacoes');
    document.getElementById('tabelaProdutosContainer').classList.toggle('d-none', tipo !== 'produtos');

    document.getElementById('btnVerGeral').classList.toggle('active', tipo === 'geral');
    document.getElementById('btnVerLocacoes').classList.toggle('active', tipo === 'locacoes');
    document.getElementById('btnVerProdutos').classList.toggle('active', tipo === 'produtos');
}

renderizarListaCaixas();
</script>
</body>
</html>
