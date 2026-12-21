<?php
date_default_timezone_set('America/Sao_Paulo');

// Inclui funções e auxiliares de banco e MQTT
include 'verificar_acesso.php';
include 'mqtt_helper.php';

// Verifica cookie de filial
if (!isset($_COOKIE["usuario_filial"])) {
    header("Location: index.php");
    exit();
}

$filial = $_COOKIE["usuario_filial"];

// Inclui conexão correta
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

// ------ PROCESSAMENTO DE AÇÕES VIA POST / MQTT ------
$mensagemFeedback = "";
$tipoFeedback = "success";

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST["action"])) {
    $action = $_POST["action"];
    
    if ($action === "lancar") {
        $descricao = trim($_POST["descricao"] ?? "");
        $categoria = trim($_POST["categoria"] ?? "");
        $valor = (float)str_replace(',', '.', $_POST["valor"] ?? "0");
        $formapagamento = trim($_POST["formapagamento"] ?? "dinheiro");
        $status = trim($_POST["status"] ?? "pago");
        $usuario = $_COOKIE["usuario_login"] ?? "Site";
        
        $horarioInput = trim($_POST["horario"] ?? "");
        $horarioMysql = null;
        if (!empty($horarioInput)) {
            $horarioMysql = str_replace('T', ' ', $horarioInput) . ':00';
        }
        
        if (!empty($descricao) && !empty($categoria) && $valor > 0) {
            $payloadData = [
                "descricao" => $descricao,
                "categoria" => $categoria,
                "valor" => $valor,
                "formapagamento" => $formapagamento,
                "status" => $status,
                "usuario" => $usuario,
                "idcaixa" => 0 // Java vai preencher com o ID do caixa aberto local
            ];
            if ($horarioMysql !== null) {
                $payloadData["horario"] = $horarioMysql;
            }
            $payload = json_encode($payloadData);
            
            if (publicarComandoMqtt($filial, "lancar_despesa " . $payload)) {
                header("Location: FluxoCaixa.php?sucesso=1");
                exit();
            } else {
                $mensagemFeedback = "Falha ao enviar comando de lançamento via rede (MQTT). Verifique o broker.";
                $tipoFeedback = "danger";
            }
        } else {
            $mensagemFeedback = "Preencha todos os campos obrigatórios com valores válidos.";
            $tipoFeedback = "danger";
        }
    }
    
    elseif ($action === "editar") {
        $id = (int)($_POST["id"] ?? 0);
        $descricao = trim($_POST["descricao"] ?? "");
        $categoria = trim($_POST["categoria"] ?? "");
        $valor = (float)str_replace(',', '.', $_POST["valor"] ?? "0");
        $formapagamento = trim($_POST["formapagamento"] ?? "dinheiro");
        $status = trim($_POST["status"] ?? "pago");
        
        $horarioInput = trim($_POST["horario"] ?? "");
        $horarioMysql = null;
        if (!empty($horarioInput)) {
            $horarioMysql = str_replace('T', ' ', $horarioInput) . ':00';
        }
        
        if ($id > 0 && !empty($descricao) && !empty($categoria) && $valor > 0) {
            $payloadData = [
                "id" => $id,
                "descricao" => $descricao,
                "categoria" => $categoria,
                "valor" => $valor,
                "formapagamento" => $formapagamento,
                "status" => $status,
                "idcaixa" => 0
            ];
            if ($horarioMysql !== null) {
                $payloadData["horario"] = $horarioMysql;
            }
            $payload = json_encode($payloadData);
            
            if (publicarComandoMqtt($filial, "editar_despesa " . $payload)) {
                header("Location: FluxoCaixa.php?sucesso=2");
                exit();
            } else {
                $mensagemFeedback = "Falha ao enviar comando de edição via rede (MQTT).";
                $tipoFeedback = "danger";
            }
        } else {
            $mensagemFeedback = "Campos inválidos para edição de despesa.";
            $tipoFeedback = "danger";
        }
    }
    
    elseif ($action === "excluir") {
        $id = (int)($_POST["id"] ?? 0);
        if ($id > 0) {
            $payload = json_encode([
                "id" => $id
            ]);
            
            if (publicarComandoMqtt($filial, "excluir_despesa " . $payload)) {
                header("Location: FluxoCaixa.php?sucesso=3");
                exit();
            } else {
                $mensagemFeedback = "Falha ao enviar comando de exclusão via rede (MQTT).";
                $tipoFeedback = "danger";
            }
        }
    }

    elseif ($action === "salvar_taxas") {
        $taxa_credito = (float)str_replace(',', '.', $_POST["taxa_credito"] ?? "0");
        $taxa_debito = (float)str_replace(',', '.', $_POST["taxa_debito"] ?? "0");
        $taxa_pix = (float)str_replace(',', '.', $_POST["taxa_pix"] ?? "0");

        $stmt = $conexao->prepare("UPDATE configuracoes SET taxa_credito = ?, taxa_debito = ?, taxa_pix = ?");
        if ($stmt) {
            $stmt->bind_param("ddd", $taxa_credito, $taxa_debito, $taxa_pix);
            if ($stmt->execute()) {
                header("Location: FluxoCaixa.php?sucesso=4");
                exit();
            } else {
                $mensagemFeedback = "Erro ao salvar taxas administrativas no banco de dados.";
                $tipoFeedback = "danger";
            }
            $stmt->close();
        } else {
            $mensagemFeedback = "Erro ao preparar query para salvar taxas.";
            $tipoFeedback = "danger";
        }
    }
}

// Mensagens de sucesso vindas do redirect
$sucessoGet = $_GET["sucesso"] ?? "";
if ($sucessoGet === "1") {
    $mensagemFeedback = "Lançamento de despesa enviado para o caixa local com sucesso! Sincronizando...";
} elseif ($sucessoGet === "2") {
    $mensagemFeedback = "Edição de despesa enviada para o caixa local com sucesso! Sincronizando...";
} elseif ($sucessoGet === "3") {
    $mensagemFeedback = "Exclusão de despesa enviada para o caixa local com sucesso! Sincronizando...";
} elseif ($sucessoGet === "4") {
    $mensagemFeedback = "Taxas administrativas salvas com sucesso!";
}

// ------ LÓGICA DE DATAS E FILTROS ------
function formatarDataMysql($data, $horaInicial = true) {
    $partes = explode('/', $data);
    if(count($partes) == 3){
        return sprintf('%04d-%02d-%02d %s', $partes[2], $partes[1], $partes[0], $horaInicial ? '00:00:00' : '23:59:59');
    }
    return date('Y-m-d H:i:s');
}

$selectedPeriod = $_POST["period"] ?? ($_GET["period"] ?? 'this_month');
switch ($selectedPeriod) {
    case "today":
        $dataInicio = date('Y-m-d') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "yesterday":
        $dataInicio = date('Y-m-d', strtotime('-1 day')) . ' 00:00:00';
        $dataFim = date('Y-m-d', strtotime('-1 day')) . ' 23:59:59';
        break;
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
        $dataInicio = date('Y-m-01', strtotime('-1 month')) . ' 00:00:00';
        $dataFim = date('Y-m-t', strtotime('-1 month')) . ' 23:59:59';
        break;
    case "this_year":
        $dataInicio = date('Y-01-01') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        break;
    case "custom":
        if (isset($_POST["data_inicio"]) && isset($_POST["data_fim"])) {
            $dataInicio = formatarDataMysql($_POST["data_inicio"], true);
            $dataFim = formatarDataMysql($_POST["data_fim"], false);
        } elseif (isset($_GET["data_inicio"]) && isset($_GET["data_fim"])) {
            $dataInicio = formatarDataMysql($_GET["data_inicio"], true);
            $dataFim = formatarDataMysql($_GET["data_fim"], false);
        } else {
            $dataInicio = date('Y-m-01') . ' 00:00:00';
            $dataFim = date('Y-m-d') . ' 23:59:59';
        }
        break;
    case "this_month":
    default:
        $dataInicio = date('Y-m-01') . ' 00:00:00';
        $dataFim = date('Y-m-d') . ' 23:59:59';
        $selectedPeriod = 'this_month';
        break;
}

// ------ OBTENÇÃO DOS DADOS DO BANCO ------

// 0. Carregar Taxas Administrativas
$taxaCredito = 0.0;
$taxaDebito = 0.0;
$taxaPix = 0.0;
$sqlConfig = "SELECT taxa_credito, taxa_debito, taxa_pix FROM configuracoes LIMIT 1";
$resConfig = $conexao->query($sqlConfig);
if ($resConfig && $rowConfig = $resConfig->fetch_assoc()) {
    $taxaCredito = (float)$rowConfig['taxa_credito'];
    $taxaDebito = (float)$rowConfig['taxa_debito'];
    $taxaPix = (float)$rowConfig['taxa_pix'];
}

// 1. Obter IDs dos Caixas abertos no período (Mesma lógica do Dre.php)
$idCaixas = [];
$sqlCaixas = "SELECT id FROM caixa WHERE horaabre >= '$dataInicio' AND horaabre <= '$dataFim'";
$resCaixas = $conexao->query($sqlCaixas);
if ($resCaixas) {
    while ($rowC = $resCaixas->fetch_assoc()) {
        $idCaixas[] = (int)$rowC['id'];
    }
}

$faturamentoTotal = 0.0;
$faturamentoMeios = [
    "Dinheiro" => 0.0,
    "Pix" => 0.0,
    "Cartão Crédito" => 0.0,
    "Cartão Débito" => 0.0,
    "Outro" => 0.0
];

if (!empty($idCaixas)) {
    $ids = implode(",", $idCaixas);

    // 1.1 Consultar Locações vinculadas aos caixas do período (sem duplicar linhas com LEFT JOIN valorcartao)
    $sqlLocacoes = "
        SELECT
            COALESCE(SUM(r.pagodinheiro), 0) AS somaDinheiro,
            COALESCE(SUM(r.pagopix), 0) AS somaPix,
            COALESCE(SUM(r.pagocartao), 0) AS somaCartao,
            (SELECT COALESCE(SUM(vc.valorcredito), 0)
             FROM valorcartao vc
             JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao
             WHERE r2.idcaixaatual IN ($ids)) AS somaCartaoCredito,
            (SELECT COALESCE(SUM(vc.valordebito), 0)
             FROM valorcartao vc
             JOIN registralocado r2 ON vc.idlocacao = r2.idlocacao
             WHERE r2.idcaixaatual IN ($ids)) AS somaCartaoDebito
        FROM registralocado r
        WHERE r.idcaixaatual IN ($ids)
    ";
    $resLoc = $conexao->query($sqlLocacoes);
    if ($resLoc && $rowLoc = $resLoc->fetch_assoc()) {
        $pgDinheiro = (float)$rowLoc['somaDinheiro'];
        $pgPix = (float)$rowLoc['somaPix'];
        $pgCartao = (float)$rowLoc['somaCartao'];
        $valCred = (float)$rowLoc['somaCartaoCredito'];
        $valDeb = (float)$rowLoc['somaCartaoDebito'];

        // Caso haja diferença de cartão sem detalhamento em valorcartao, aloca como crédito (fallback)
        $difCartao = $pgCartao - ($valCred + $valDeb);
        if ($difCartao > 0.009) {
            $valCred += $difCartao;
        }

        $faturamentoTotal += ($pgDinheiro + $pgPix + $pgCartao);
        $faturamentoMeios["Dinheiro"] += $pgDinheiro;
        $faturamentoMeios["Pix"] += $pgPix;
        $faturamentoMeios["Cartão Crédito"] += $valCred;
        $faturamentoMeios["Cartão Débito"] += $valDeb;
    }

    // 1.2 Consultar Vendas Avulsas vinculadas aos caixas do período (excluindo adiantamentos, igual ao Dre.php)
    $sqlVendas = "SELECT formapagamento, SUM(valortotal) AS total
                  FROM vendas_avulsas
                  WHERE idcaixa IN ($ids) AND tipo != 'adiantamento'
                  GROUP BY formapagamento";
    $resVendas = $conexao->query($sqlVendas);
    if ($resVendas) {
        while ($row = $resVendas->fetch_assoc()) {
            $total = (float)$row['total'];
            $pgto = strtolower(trim($row['formapagamento'] ?? ''));

            $faturamentoTotal += $total;
            if ($pgto === "dinheiro") {
                $faturamentoMeios["Dinheiro"] += $total;
            } elseif ($pgto === "pix") {
                $faturamentoMeios["Pix"] += $total;
            } elseif ($pgto === "credito" || $pgto === "cartao") {
                $faturamentoMeios["Cartão Crédito"] += $total;
            } elseif ($pgto === "debito") {
                $faturamentoMeios["Cartão Débito"] += $total;
            } else {
                $faturamentoMeios["Outro"] += $total;
            }
        }
    }
}

// Calcular Taxas Administrativas como despesa
$totalDespesasVal = 0.0;
$despesasCategorias = [];
$lancamentosPorCategoria = [];

$totCred = $faturamentoMeios["Cartão Crédito"];
$totDeb = $faturamentoMeios["Cartão Débito"];
$totPix = $faturamentoMeios["Pix"];

$valorTaxasCalculado = ($totCred * $taxaCredito / 100.0) + ($totDeb * $taxaDebito / 100.0) + ($totPix * $taxaPix / 100.0);
if ($valorTaxasCalculado > 0) {
    $totalDespesasVal += $valorTaxasCalculado;
    $catTaxa = "Taxas Administrativas (Cartões/Pix)";
    $despesasCategorias[$catTaxa] = $valorTaxasCalculado;
    $lancamentosPorCategoria[$catTaxa] = [];
    if ($totCred * $taxaCredito > 0) {
        $lancamentosPorCategoria[$catTaxa][] = [
            'id' => 0, 'data' => $dataFim, 'descricao' => 'Taxa Cartão Crédito (' . number_format($taxaCredito, 2, ',', '.') . '% sobre R$ ' . number_format($totCred, 2, ',', '.') . ')',
            'categoria' => $catTaxa, 'valor' => round($totCred * $taxaCredito / 100.0, 2), 'formapagamento' => 'CRÉDITO', 'status' => 'Calculado', 'bloqueado' => true
        ];
    }
    if ($totDeb * $taxaDebito > 0) {
        $lancamentosPorCategoria[$catTaxa][] = [
            'id' => 0, 'data' => $dataFim, 'descricao' => 'Taxa Cartão Débito (' . number_format($taxaDebito, 2, ',', '.') . '% sobre R$ ' . number_format($totDeb, 2, ',', '.') . ')',
            'categoria' => $catTaxa, 'valor' => round($totDeb * $taxaDebito / 100.0, 2), 'formapagamento' => 'DÉBITO', 'status' => 'Calculado', 'bloqueado' => true
        ];
    }
    if ($totPix * $taxaPix > 0) {
        $lancamentosPorCategoria[$catTaxa][] = [
            'id' => 0, 'data' => $dataFim, 'descricao' => 'Taxa Pix (' . number_format($taxaPix, 2, ',', '.') . '% sobre R$ ' . number_format($totPix, 2, ',', '.') . ')',
            'categoria' => $catTaxa, 'valor' => round($totPix * $taxaPix / 100.0, 2), 'formapagamento' => 'PIX', 'status' => 'Calculado', 'bloqueado' => true
        ];
    }
}

// 3. Consultar Retiradas/Sangrias (Despesa)
$retiradas = [];
$sqlRetiradas = "SELECT id, horario, valor, quem, justificativa FROM retiradas_caixa 
                 WHERE horario >= '$dataInicio' AND horario <= '$dataFim' ORDER BY horario";
$resRet = $conexao->query($sqlRetiradas);
if ($resRet) {
    while ($row = $resRet->fetch_assoc()) {
        $id = (int)$row['id'];
        $total = (float)$row['valor'];
        $totalDespesasVal += $total;

        if (!isset($despesasCategorias["Retiradas/Sangrias"])) {
            $despesasCategorias["Retiradas/Sangrias"] = 0.0;
        }
        $despesasCategorias["Retiradas/Sangrias"] += $total;

        $itemRet = [
            'id' => $id,
            'data' => $row['horario'],
            'tipo' => 'Retirada Caixa',
            'descricao' => 'Quem: ' . $row['quem'] . ' - ' . $row['justificativa'],
            'categoria' => 'Retirada/Sangria',
            'valor' => $total,
            'formapagamento' => 'DINHEIRO',
            'status' => 'Pago',
            'bloqueado' => true
        ];
        $retiradas[] = $itemRet;
        $lancamentosPorCategoria["Retiradas/Sangrias"][] = $itemRet;
    }
}

// 4. Consultar Despesas (Despesa)
$despesasExibir = [];
$sqlDespesas = "SELECT id, horario, valor, descricao, categoria, formapagamento, status FROM despesas 
                WHERE horario >= '$dataInicio' AND horario <= '$dataFim' ORDER BY horario";
$resDesp = $conexao->query($sqlDespesas);
if ($resDesp) {
    while ($row = $resDesp->fetch_assoc()) {
        $id = (int)$row['id'];
        $total = (float)$row['valor'];
        $cat = $row['categoria'];
        $totalDespesasVal += $total;

        if (!isset($despesasCategorias[$cat])) {
            $despesasCategorias[$cat] = 0.0;
        }
        $despesasCategorias[$cat] += $total;

        $itemDesp = [
            'id' => $id,
            'data' => $row['horario'],
            'tipo' => 'Despesa (' . $cat . ')',
            'descricao' => $row['descricao'],
            'categoria' => $cat,
            'valor' => $total,
            'formapagamento' => strtoupper($row['formapagamento']),
            'status' => ucfirst($row['status']),
            'bloqueado' => false
        ];
        $despesasExibir[] = $itemDesp;
        $lancamentosPorCategoria[$cat][] = $itemDesp;
    }
}

// Mesclar despesas e retiradas na tabela detalhada (ordenada por data)
$todosLancamentos = array_merge($despesasExibir, $retiradas);
usort($todosLancamentos, function ($a, $b) {
    return strcmp($a['data'], $b['data']);
});

// 5. Consultar Adiantamentos de Funcionários (seguindo os caixas do período igual ao DRE)
$adiantamentos = [];
$totalAdiantamentosVal = 0.0;
if (!empty($idCaixas)) {
    $ids = implode(",", $idCaixas);
    $sqlAdiantamentos = "SELECT horario, descricao, quantidade, valorunidade, valortotal FROM vendas_avulsas 
                         WHERE tipo = 'adiantamento' AND idcaixa IN ($ids) ORDER BY horario";
    $resAd = $conexao->query($sqlAdiantamentos);
    if ($resAd) {
        while ($row = $resAd->fetch_assoc()) {
            $desc = $row['descricao'];
            $qtd = (int)$row['quantidade'];
            $valUnit = (float)$row['valorunidade'];
            $total = (float)$row['valortotal'];
            $totalAdiantamentosVal += $total;

            $func = "Desconhecido";
            if (strpos($desc, "[Funcionário: ") !== false && strpos($desc, "]") !== false) {
                $start = strpos($desc, "[Funcionário: ") + 14;
                $end = strpos($desc, "]", $start);
                $func = substr($desc, $start, $end - $start);
            }

            $adiantamentos[] = [
                'data' => $row['horario'],
                'funcionario' => $func,
                'descricao' => $desc,
                'quantidade' => $qtd,
                'valorunidade' => $valUnit,
                'valortotal' => $total
            ];
        }
    }
}

$saldoLiquido = $faturamentoTotal - $totalDespesasVal;

$conexao->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fluxo de Caixa - <?= ucfirst($filial) ?></title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="//code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css">
    
    <!-- Google Fonts - Inter & Outfit -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://code.jquery.com/ui/1.13.2/jquery-ui.js"></script>
    
    <style>
        :root {
            --bg-color: #f8fafc;
            --card-bg: #ffffff;
            --card-border: rgba(0, 0, 0, 0.08);
            --text-color: #1e293b;
            --font-primary: 'Inter', sans-serif;
            --font-title: 'Outfit', sans-serif;
        }

        body {
            background-color: var(--bg-color);
            color: var(--text-color);
            font-family: var(--font-primary);
            margin-bottom: 95px;
        }
        
        .main-container {
            max-width: 1200px;
            margin-top: 16px;
            padding-left: 12px;
            padding-right: 12px;
        }

        @media (min-width: 768px) {
            .main-container {
                margin-top: 30px;
                padding-left: 15px;
                padding-right: 15px;
            }
        }

        .title-gradient {
            font-family: var(--font-title);
            background: linear-gradient(45deg, #1e3a8a, #3b82f6);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            font-weight: 800;
        }

        /* Premium Light Panels */
        .glass-panel {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 14px;
            box-shadow: 0 8px 24px -10px rgba(0, 0, 0, 0.08);
        }

        @media (min-width: 768px) {
            .glass-panel {
                border-radius: 16px;
                padding: 20px;
            }
        }

        .metric-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            padding: 14px 16px;
            transition: all 0.3s ease;
            box-shadow: 0 8px 24px -10px rgba(0, 0, 0, 0.08);
        }

        @media (min-width: 768px) {
            .metric-card {
                border-radius: 16px;
                padding: 20px;
            }
            .metric-card:hover {
                transform: translateY(-4px);
                box-shadow: 0 15px 35px -10px rgba(0, 0, 0, 0.12);
            }
        }

        .metric-label {
            font-size: 0.75rem;
            letter-spacing: 0.8px;
        }

        .metric-value {
            font-size: 1.35rem;
        }

        @media (min-width: 768px) {
            .metric-label {
                font-size: 0.8rem;
                letter-spacing: 1px;
            }
            .metric-value {
                font-size: 1.75rem;
            }
        }

        .btn-premium {
            background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
            border: none;
            color: white;
            font-weight: 600;
            transition: all 0.2s ease;
        }

        .btn-premium:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(59, 130, 246, 0.4);
            background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%);
            color: white;
        }

        .badge-receita {
            background-color: rgba(16, 185, 129, 0.15);
            color: #10b981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .badge-despesa {
            background-color: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .badge-retirada {
            background-color: rgba(245, 158, 11, 0.15);
            color: #d97706;
            border: 1px solid rgba(245, 158, 11, 0.3);
        }

        /* Table custom styling */
        .custom-table {
            background: var(--card-bg);
            color: var(--text-color);
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid var(--card-border);
            box-shadow: 0 10px 30px -10px rgba(0, 0, 0, 0.08);
        }

        .custom-table th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 600;
            border-bottom: 2px solid rgba(0, 0, 0, 0.08);
            padding: 11px 10px;
            font-size: 0.82rem;
        }

        .custom-table td {
            padding: 10px;
            border-bottom: 1px solid rgba(0, 0, 0, 0.05);
            vertical-align: middle;
            font-size: 0.88rem;
        }

        @media (min-width: 768px) {
            .custom-table th {
                padding: 14px;
                font-size: 0.95rem;
            }
            .custom-table td {
                padding: 12px 14px;
                font-size: 0.95rem;
            }
        }

        .custom-table tr:hover td {
            background: #f8fafc;
        }

        .form-control, .form-select {
            background-color: #ffffff;
            border: 1px solid rgba(0, 0, 0, 0.15);
            color: var(--text-color);
            font-size: 16px; /* Evita zoom automático no iOS */
        }

        @media (min-width: 768px) {
            .form-control, .form-select {
                font-size: 0.95rem;
            }
        }

        .form-control:focus, .form-select:focus {
            background-color: #ffffff;
            border-color: #3b82f6;
            color: var(--text-color);
            box-shadow: 0 0 0 0.25rem rgba(59, 130, 246, 0.25);
        }

        .modal-content {
            background-color: #ffffff;
            border: 1px solid rgba(0, 0, 0, 0.1);
            color: var(--text-color);
            border-radius: 16px;
        }

        .modal-header {
            border-bottom: 1px solid rgba(0, 0, 0, 0.08);
        }

        .modal-footer {
            border-top: 1px solid rgba(0, 0, 0, 0.08);
        }

        .dre-cat-clickable {
            cursor: pointer;
            transition: background-color 0.15s ease;
        }
        .dre-cat-clickable:hover td {
            background-color: rgba(37, 99, 235, 0.07) !important;
        }
        .dre-cat-clickable .cat-hint-icon {
            opacity: 0.45;
            transition: transform 0.15s ease, opacity 0.15s ease;
        }
        .dre-cat-clickable:hover .cat-hint-icon {
            opacity: 1;
            transform: translateX(2px);
            color: #2563eb;
        }

        /* Navigation Tabs Customization - Mobile First Scrollable */
        .nav-tabs-premium {
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 16px;
            flex-wrap: nowrap;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none;
            gap: 4px;
        }

        .nav-tabs-premium::-webkit-scrollbar {
            display: none;
        }

        .nav-tabs-premium .nav-item {
            flex: 0 0 auto;
        }

        .nav-tabs-premium .nav-link {
            border: none;
            color: #64748b;
            font-weight: 600;
            padding: 10px 14px;
            font-size: 0.88rem;
            white-space: nowrap;
            position: relative;
            background: transparent;
            transition: color 0.2s ease;
        }

        @media (min-width: 768px) {
            .nav-tabs-premium {
                margin-bottom: 20px;
            }
            .nav-tabs-premium .nav-link {
                padding: 12px 20px;
                font-size: 1rem;
            }
        }

        .nav-tabs-premium .nav-link:hover {
            color: #1e3a8a;
        }

        .nav-tabs-premium .nav-link.active {
            color: #2563eb;
            background: transparent;
        }

        .nav-tabs-premium .nav-link.active::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            height: 3px;
            background-color: #2563eb;
            border-radius: 3px;
        }

        .dre-header-row {
            background-color: #f1f5f9 !important;
            font-weight: 700;
            color: #1e293b;
        }

        .dre-total-row {
            font-weight: 700;
            background-color: #f8fafc !important;
            border-top: 2px solid #cbd5e1;
        }

        .dre-indent {
            padding-left: 16px !important;
        }

        @media (min-width: 768px) {
            .dre-indent {
                padding-left: 25px !important;
            }
        }

        /* Mobile First Cards for Lançamentos & Adiantamentos */
        .mobile-item-card {
            background: #ffffff;
            border: 1px solid rgba(0, 0, 0, 0.08);
            border-left: 4px solid #ef4444;
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 10px;
            box-shadow: 0 4px 12px -4px rgba(0, 0, 0, 0.06);
        }

        .mobile-item-card.card-retirada {
            border-left-color: #f59e0b;
        }

        .mobile-item-card.card-adiantamento {
            border-left-color: #3b82f6;
        }

        .mobile-card-title {
            font-weight: 700;
            font-size: 0.96rem;
            color: #1e293b;
            line-height: 1.3;
            word-break: break-word;
        }

        .mobile-card-value {
            font-weight: 700;
            font-size: 1rem;
            white-space: nowrap;
        }

        .mobile-card-meta {
            font-size: 0.78rem;
            color: #64748b;
        }

        /* Print formatting */
        @media print {
            body {
                background-color: white !important;
                color: black !important;
                margin-bottom: 0;
            }
            .fixed-bottom, .navbar, .glass-panel, .btn-action, .btn-premium, .modal, .toast, .nav-tabs-premium, .mobile-cards-list {
                display: none !important;
            }
            .desktop-table-view {
                display: block !important;
            }
            .main-container {
                max-width: 100% !important;
                margin-top: 0 !important;
            }
            .custom-table {
                background: white !important;
                color: black !important;
                border: 1px solid #ccc !important;
            }
            .custom-table th {
                background: #f0f0f0 !important;
                color: black !important;
                border-bottom: 2px solid #ccc !important;
            }
            .custom-table td {
                border-bottom: 1px solid #eee !important;
            }
            .metric-card {
                border: 1px solid #ccc !important;
                background: white !important;
                color: black !important;
            }
            .text-success, .text-danger, .text-warning, .text-info {
                color: black !important;
            }
        }
    </style>
</head>
<body>
    <div class="container main-container">
        
        <!-- Header Responsivo (Mobile First) -->
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-stretch align-items-md-center gap-3 mb-3 mb-md-4">
            <div>
                <h2 class="title-gradient mb-0 fs-3 fs-md-2">Fluxo de Caixa</h2>
                <p class="text-muted mb-0 small">Gestão e acompanhamento das finanças de <?= ucfirst($filial) ?></p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-premium flex-fill flex-md-grow-0 d-inline-flex align-items-center justify-content-center gap-2 py-2 px-3 btn-action" data-bs-toggle="modal" data-bs-target="#modalLancar">
                    <i class="bi bi-plus-circle-fill"></i> Lançar Despesa
                </button>
                <button onclick="window.print()" class="btn btn-outline-secondary d-inline-flex align-items-center justify-content-center gap-2 py-2 px-3 btn-action">
                    <i class="bi bi-printer-fill"></i> <span class="d-none d-sm-inline">Imprimir / PDF</span>
                </button>
            </div>
        </div>

        <!-- Feedback Alert Toast -->
        <?php if (!empty($mensagemFeedback)): ?>
            <div class="alert alert-<?= $tipoFeedback ?> alert-dismissible fade show border-0 shadow-sm mb-3 rounded-3" role="alert">
                <i class="bi bi-info-circle-fill me-2"></i>
                <?= $mensagemFeedback ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Cards de Resumo (Compactos no Mobile, Amplos no Desktop) -->
        <div id="fluxo-kpis" class="row g-2 g-md-4 mb-3 mb-md-4" style="transition: opacity 0.2s ease;">
            <div class="col-12 col-md-4">
                <div class="metric-card d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-muted d-block text-uppercase fw-semibold metric-label">Total Faturamento</span>
                        <h3 class="fw-bold mt-1 mb-0 text-success metric-value">R$ <?= number_format($faturamentoTotal, 2, ',', '.') ?></h3>
                    </div>
                    <i class="bi bi-arrow-up-circle-fill text-success fs-2 fs-md-1 opacity-75"></i>
                </div>
            </div>
            <div class="col-6 col-md-4">
                <div class="metric-card d-flex align-items-center justify-content-between h-100">
                    <div>
                        <span class="text-muted d-block text-uppercase fw-semibold metric-label">Total Despesas</span>
                        <h3 class="fw-bold mt-1 mb-0 text-danger metric-value">R$ <?= number_format($totalDespesasVal, 2, ',', '.') ?></h3>
                    </div>
                    <i class="bi bi-arrow-down-circle-fill text-danger fs-3 fs-md-1 opacity-75 d-none d-sm-inline"></i>
                </div>
            </div>
            <div class="col-6 col-md-4">
                <div class="metric-card d-flex align-items-center justify-content-between h-100">
                    <div>
                        <span class="text-muted d-block text-uppercase fw-semibold metric-label">Resultado Líquido</span>
                        <h3 class="fw-bold mt-1 mb-0 <?= $saldoLiquido >= 0 ? 'text-primary' : 'text-danger' ?> metric-value">
                            R$ <?= number_format($saldoLiquido, 2, ',', '.') ?>
                        </h3>
                    </div>
                    <i class="bi bi-wallet2 <?= $saldoLiquido >= 0 ? 'text-primary' : 'text-danger' ?> fs-3 fs-md-1 opacity-75 d-none d-sm-inline"></i>
                </div>
            </div>
        </div>

        <!-- Filtro Panel -->
        <div class="glass-panel mb-3 mb-md-4">
            <form id="formFiltroFluxo" method="post" action="FluxoCaixa.php" class="row g-2 g-md-3 align-items-end">
                <div class="col-12 col-md-4">
                    <label for="period" class="form-label fw-bold text-muted small mb-1">Período</label>
                    <select name="period" id="period" class="form-select">
                        <option value="today" <?= ($selectedPeriod == 'today' ? 'selected' : ''); ?>>Hoje</option>
                        <option value="yesterday" <?= ($selectedPeriod == 'yesterday' ? 'selected' : ''); ?>>Ontem</option>
                        <option value="7" <?= ($selectedPeriod == '7' ? 'selected' : ''); ?>>Últimos 7 dias</option>
                        <option value="15" <?= ($selectedPeriod == '15' ? 'selected' : ''); ?>>Últimos 15 dias</option>
                        <option value="30" <?= ($selectedPeriod == '30' ? 'selected' : ''); ?>>Últimos 30 dias</option>
                        <option value="this_month" <?= ($selectedPeriod == 'this_month' ? 'selected' : ''); ?>>Este Mês</option>
                        <option value="last_month" <?= ($selectedPeriod == 'last_month' ? 'selected' : ''); ?>>Mês Passado</option>
                        <option value="this_year" <?= ($selectedPeriod == 'this_year' ? 'selected' : ''); ?>>Anual (Este Ano)</option>
                        <option value="custom" <?= ($selectedPeriod == 'custom' ? 'selected' : ''); ?>>Período Personalizado</option>
                    </select>
                </div>

                <div id="custom_period" class="col-12 col-md-6 row g-2 m-0" style="display: <?= ($selectedPeriod == 'custom' ? 'flex' : 'none'); ?>;">
                    <div class="col-6 ps-0">
                        <label for="data_inicio" class="form-label fw-bold text-muted small mb-1">Início</label>
                        <input type="text" id="data_inicio" name="data_inicio" class="form-control"
                            value="<?= ($selectedPeriod == 'custom' && isset($_POST['data_inicio']) ? htmlspecialchars($_POST['data_inicio']) : (isset($_GET['data_inicio']) ? htmlspecialchars($_GET['data_inicio']) : '')); ?>"
                            placeholder="dd/mm/aaaa" autocomplete="off">
                    </div>
                    <div class="col-6 pe-0">
                        <label for="data_fim" class="form-label fw-bold text-muted small mb-1">Fim</label>
                        <input type="text" id="data_fim" name="data_fim" class="form-control"
                            value="<?= ($selectedPeriod == 'custom' && isset($_POST['data_fim']) ? htmlspecialchars($_POST['data_fim']) : (isset($_GET['data_fim']) ? htmlspecialchars($_GET['data_fim']) : '')); ?>"
                            placeholder="dd/mm/aaaa" autocomplete="off">
                    </div>
                </div>

                <div class="col-12 col-md-2 d-grid">
                    <button type="submit" class="btn btn-primary fw-semibold py-2">
                        <i class="bi bi-funnel-fill me-1"></i> Filtrar
                    </button>
                </div>
            </form>
        </div>

        <!-- Abas do Fluxo de Caixa (Rolagem horizontal suave no mobile) -->
        <ul class="nav nav-tabs nav-tabs-premium" id="fluxoTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="resumo-tab" data-bs-toggle="tab" data-bs-target="#resumo-pane" type="button" role="tab" aria-controls="resumo-pane" aria-selected="true">
                    <i class="bi bi-bar-chart-line me-1"></i> Resumo (DRE)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="lancamentos-tab" data-bs-toggle="tab" data-bs-target="#lancamentos-pane" type="button" role="tab" aria-controls="lancamentos-pane" aria-selected="false">
                    <i class="bi bi-receipt me-1"></i> Despesas
                    <?php if (!empty($todosLancamentos)): ?>
                        <span class="badge rounded-pill bg-danger ms-1"><?= count($todosLancamentos) ?></span>
                    <?php endif; ?>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="adiantamentos-tab" data-bs-toggle="tab" data-bs-target="#adiantamentos-pane" type="button" role="tab" aria-controls="adiantamentos-pane" aria-selected="false">
                    <i class="bi bi-people me-1"></i> Adiantamentos
                    <?php if (!empty($adiantamentos)): ?>
                        <span class="badge rounded-pill bg-primary ms-1"><?= count($adiantamentos) ?></span>
                    <?php endif; ?>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="taxas-tab" data-bs-toggle="tab" data-bs-target="#taxas-pane" type="button" role="tab" aria-controls="taxas-pane" aria-selected="false">
                    <i class="bi bi-percent me-1"></i> Taxas
                </button>
            </li>
        </ul>

        <div class="tab-content" id="fluxoTabsContent">
            <!-- ABA 1: RESUMO GERENCIAL DRE -->
            <div class="tab-pane fade show active" id="resumo-pane" role="tabpanel" aria-labelledby="resumo-tab" tabindex="0">
                <div class="table-responsive custom-table shadow-sm">
                    <table class="table mb-0">
                        <thead>
                            <tr>
                                <th>Categoria / Centro de Custo</th>
                                <th class="text-end text-nowrap">Valor (R$)</th>
                                <th class="text-end text-nowrap">Part. (%)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- SEÇÃO RECEITAS -->
                            <tr class="dre-header-row">
                                <td colspan="3">FATURAMENTO (RECEITAS)</td>
                            </tr>
                            <?php foreach ($faturamentoMeios as $meio => $valor): ?>
                                <?php if ($valor > 0): ?>
                                    <?php $perc = $faturamentoTotal > 0 ? ($valor / $faturamentoTotal) * 100.0 : 0.0; ?>
                                    <tr>
                                        <td class="dre-indent"><?= strtoupper($meio) ?></td>
                                        <td class="text-end fw-semibold text-nowrap">R$ <?= number_format($valor, 2, ',', '.') ?></td>
                                        <td class="text-end text-muted text-nowrap"><?= number_format($perc, 1, ',', '.') ?> %</td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <tr class="dre-total-row">
                                <td>TOTAL FATURAMENTO</td>
                                <td class="text-end text-success text-nowrap">R$ <?= number_format($faturamentoTotal, 2, ',', '.') ?></td>
                                <td class="text-end text-nowrap">100,0 %</td>
                            </tr>

                            <!-- ESPAÇADOR -->
                            <tr><td colspan="3" style="height: 12px; border: none; background: transparent;"></td></tr>

                            <!-- SEÇÃO DESPESAS -->
                            <tr class="dre-header-row">
                                <td colspan="3">DESPESAS POR CENTRO DE CUSTO <span class="fw-normal text-muted small ms-1">(clique para ver lançamentos)</span></td>
                            </tr>
                            <?php if (empty($despesasCategorias)): ?>
                                <tr>
                                    <td colspan="3" class="text-center py-3 text-muted">Nenhuma despesa ou taxa gerada no período.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($despesasCategorias as $cat => $valor): ?>
                                    <?php
                                        $perc = $faturamentoTotal > 0 ? ($valor / $faturamentoTotal) * 100.0 : 0.0;
                                        $qtdCat = isset($lancamentosPorCategoria[$cat]) ? count($lancamentosPorCategoria[$cat]) : 0;
                                    ?>
                                    <tr class="dre-cat-clickable" onclick="abrirModalCategoria(<?= htmlspecialchars(json_encode($cat, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)" title="Clique para ver os lançamentos de <?= htmlspecialchars($cat) ?>">
                                        <td class="dre-indent">
                                            <?= htmlspecialchars(mb_strtoupper($cat, 'UTF-8')) ?>
                                            <?php if ($qtdCat > 0): ?>
                                                <span class="badge rounded-pill bg-light text-secondary border ms-1" style="font-size: 0.7rem;"><?= $qtdCat ?></span>
                                            <?php endif; ?>
                                            <i class="bi bi-chevron-right small ms-1 cat-hint-icon"></i>
                                        </td>
                                        <td class="text-end fw-semibold text-nowrap">- R$ <?= number_format($valor, 2, ',', '.') ?></td>
                                        <td class="text-end text-danger text-nowrap"><?= number_format($perc, 1, ',', '.') ?> %</td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <tr class="dre-total-row">
                                <td>TOTAL DESPESAS</td>
                                <td class="text-end text-danger text-nowrap">- R$ <?= number_format($totalDespesasVal, 2, ',', '.') ?></td>
                                <td class="text-end text-danger text-nowrap"><?= number_format($faturamentoTotal > 0 ? ($totalDespesasVal / $faturamentoTotal) * 100.0 : 0.0, 1, ',', '.') ?> %</td>
                            </tr>

                            <!-- ESPAÇADOR -->
                            <tr><td colspan="3" style="height: 12px; border: none; background: transparent;"></td></tr>

                            <!-- RESULTADO LIQUIDO -->
                            <tr class="dre-header-row">
                                <td>RESULTADO GERAL DO PERÍODO</td>
                                <td class="text-end text-nowrap <?= $saldoLiquido >= 0 ? 'text-success' : 'text-danger' ?>">
                                    R$ <?= number_format($saldoLiquido, 2, ',', '.') ?>
                                </td>
                                <td class="text-end text-nowrap <?= $saldoLiquido >= 0 ? 'text-success' : 'text-danger' ?>">
                                    <?= number_format($faturamentoTotal > 0 ? ($saldoLiquido / $faturamentoTotal) * 100.0 : 0.0, 1, ',', '.') ?> %
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <script type="application/json" id="fluxo-cat-data"><?= json_encode($lancamentosPorCategoria, JSON_UNESCAPED_UNICODE) ?></script>
            </div>

            <!-- ABA 2: LANÇAMENTOS DE DESPESAS -->
            <div class="tab-pane fade" id="lancamentos-pane" role="tabpanel" aria-labelledby="lancamentos-tab" tabindex="0">
                
                <!-- Visão Mobile (Cards fáceis de ler no celular) -->
                <div class="d-md-none mobile-cards-list">
                    <?php if (empty($todosLancamentos)): ?>
                        <div class="glass-panel text-center py-4 text-muted">
                            <i class="bi bi-inbox fs-2 d-block mb-2 opacity-50"></i>
                            Nenhum lançamento de despesa ou retirada encontrado para o período selecionado.
                        </div>
                    <?php else: ?>
                        <?php foreach ($todosLancamentos as $mov): ?>
                            <?php $isRetirada = ($mov['categoria'] === 'Retirada/Sangria'); ?>
                            <div class="mobile-item-card <?= $isRetirada ? 'card-retirada' : '' ?>">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <div class="mobile-card-title"><?= htmlspecialchars($mov['descricao']) ?></div>
                                    <div class="mobile-card-value text-danger">- R$ <?= number_format($mov['valor'], 2, ',', '.') ?></div>
                                </div>

                                <div class="d-flex flex-wrap align-items-center gap-1 mb-2">
                                    <span class="badge rounded-pill <?= $isRetirada ? 'badge-retirada' : 'badge-despesa' ?>">
                                        <?= $isRetirada ? 'Retirada' : 'Despesa' ?>
                                    </span>
                                    <span class="badge bg-light text-dark border">
                                        <?= htmlspecialchars($mov['categoria']) ?>
                                    </span>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis text-uppercase">
                                        <?= htmlspecialchars($mov['formapagamento']) ?>
                                    </span>
                                    <span class="badge text-bg-<?= strtolower($mov['status']) === 'pago' ? 'success' : 'secondary' ?>">
                                        <?= htmlspecialchars($mov['status']) ?>
                                    </span>
                                </div>

                                <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                                    <span class="mobile-card-meta">
                                        <i class="bi bi-clock me-1"></i><?= date('d/m/Y H:i', strtotime($mov['data'])) ?>
                                    </span>
                                    <div class="btn-action">
                                        <?php if (!$mov['bloqueado']): ?>
                                            <button onclick="abrirModalEdicao(<?= htmlspecialchars(json_encode($mov)) ?>)" class="btn btn-sm btn-outline-warning px-2 py-1 me-1">
                                                <i class="bi bi-pencil-square me-1"></i>Editar
                                            </button>
                                            <button onclick="confirmarExclusao(<?= $mov['id'] ?>, <?= htmlspecialchars(json_encode($mov['descricao'])) ?>)" class="btn btn-sm btn-outline-danger px-2 py-1">
                                                <i class="bi bi-trash-fill"></i>
                                            </button>
                                        <?php else: ?>
                                            <span class="text-muted small"><i class="bi bi-lock-fill me-1"></i>Caixa</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Visão Desktop (Tabela Completa) -->
                <div class="d-none d-md-block desktop-table-view">
                    <div class="table-responsive custom-table shadow-sm">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Data/Hora</th>
                                    <th>Tipo</th>
                                    <th>Descrição</th>
                                    <th>Categoria / Centro de Custo</th>
                                    <th class="text-nowrap">Valor</th>
                                    <th>Forma Pgto</th>
                                    <th>Status</th>
                                    <th class="text-end btn-action">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($todosLancamentos)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-4 text-muted">Nenhum lançamento de despesa ou retirada encontrado para o período selecionado.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($todosLancamentos as $mov): ?>
                                        <tr>
                                            <td class="text-nowrap"><?= date('d/m/Y H:i', strtotime($mov['data'])) ?></td>
                                            <td>
                                                <span class="badge rounded-pill <?= $mov['categoria'] === 'Retirada/Sangria' ? 'badge-retirada' : 'badge-despesa' ?>">
                                                    <?= $mov['categoria'] === 'Retirada/Sangria' ? 'Retirada' : 'Despesa' ?>
                                                </span>
                                            </td>
                                            <td><?= htmlspecialchars($mov['descricao']) ?></td>
                                            <td><?= htmlspecialchars($mov['categoria']) ?></td>
                                            <td class="fw-bold text-danger text-nowrap">
                                                - R$ <?= number_format($mov['valor'], 2, ',', '.') ?>
                                            </td>
                                            <td><span class="text-uppercase"><?= htmlspecialchars($mov['formapagamento']) ?></span></td>
                                            <td>
                                                <span class="badge text-bg-<?= strtolower($mov['status']) === 'pago' ? 'success' : 'secondary' ?>">
                                                    <?= htmlspecialchars($mov['status']) ?>
                                                </span>
                                            </td>
                                            <td class="text-end text-nowrap btn-action">
                                                <?php if (!$mov['bloqueado']): ?>
                                                    <button onclick="abrirModalEdicao(<?= htmlspecialchars(json_encode($mov)) ?>)" class="btn btn-sm btn-outline-warning me-1">
                                                        <i class="bi bi-pencil-square"></i>
                                                    </button>
                                                    <button onclick="confirmarExclusao(<?= $mov['id'] ?>, <?= htmlspecialchars(json_encode($mov['descricao'])) ?>)" class="btn btn-sm btn-outline-danger">
                                                        <i class="bi bi-trash-fill"></i>
                                                    </button>
                                                <?php else: ?>
                                                    <span class="text-muted" style="font-size: 0.8rem;">Bloqueado</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ABA 3: ADIANTAMENTOS DE FUNCIONÁRIOS -->
            <div class="tab-pane fade" id="adiantamentos-pane" role="tabpanel" aria-labelledby="adiantamentos-tab" tabindex="0">
                
                <!-- Visão Mobile (Cards de Adiantamentos) -->
                <div class="d-md-none mobile-cards-list mb-3">
                    <?php if (empty($adiantamentos)): ?>
                        <div class="glass-panel text-center py-4 text-muted">
                            <i class="bi bi-person-badge fs-2 d-block mb-2 opacity-50"></i>
                            Nenhum adiantamento de funcionário no período.
                        </div>
                    <?php else: ?>
                        <?php foreach ($adiantamentos as $ad): ?>
                            <div class="mobile-item-card card-adiantamento">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <div class="mobile-card-title text-primary">
                                        <i class="bi bi-person-fill me-1"></i><?= htmlspecialchars($ad['funcionario']) ?>
                                    </div>
                                    <div class="mobile-card-value text-dark">
                                        R$ <?= number_format($ad['valortotal'], 2, ',', '.') ?>
                                    </div>
                                </div>
                                <div class="small text-dark mb-2"><?= htmlspecialchars($ad['descricao']) ?></div>
                                <div class="d-flex justify-content-between align-items-center pt-2 border-top mobile-card-meta">
                                    <span><i class="bi bi-clock me-1"></i><?= date('d/m/Y H:i', strtotime($ad['data'])) ?></span>
                                    <span><?= $ad['quantidade'] ?>x R$ <?= number_format($ad['valorunidade'], 2, ',', '.') ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Visão Desktop (Tabela de Adiantamentos) -->
                <div class="d-none d-md-block desktop-table-view mb-3">
                    <div class="table-responsive custom-table shadow-sm">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Data/Hora</th>
                                    <th>Funcionário</th>
                                    <th>Produto/Descrição</th>
                                    <th class="text-center">Quantidade</th>
                                    <th class="text-end text-nowrap">Valor Unit.</th>
                                    <th class="text-end text-nowrap">Valor Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($adiantamentos)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-4 text-muted">Nenhum adiantamento de funcionário no período.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($adiantamentos as $ad): ?>
                                        <tr>
                                            <td class="text-nowrap"><?= date('d/m/Y H:i', strtotime($ad['data'])) ?></td>
                                            <td class="fw-bold"><?= htmlspecialchars($ad['funcionario']) ?></td>
                                            <td><?= htmlspecialchars($ad['descricao']) ?></td>
                                            <td class="text-center"><?= $ad['quantidade'] ?></td>
                                            <td class="text-end text-nowrap">R$ <?= number_format($ad['valorunidade'], 2, ',', '.') ?></td>
                                            <td class="text-end fw-bold text-nowrap">R$ <?= number_format($ad['valortotal'], 2, ',', '.') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="glass-panel text-center text-md-end py-3">
                    <h5 class="fw-bold mb-0 text-primary fs-6 fs-md-5">Total Adiantamentos no Período: R$ <?= number_format($totalAdiantamentosVal, 2, ',', '.') ?></h5>
                </div>
            </div>

            <!-- ABA 4: TAXAS ADMINISTRATIVAS -->
            <div class="tab-pane fade" id="taxas-pane" role="tabpanel" aria-labelledby="taxas-tab" tabindex="0">
                <div class="glass-panel">
                    <form method="post" action="FluxoCaixa.php">
                        <input type="hidden" name="action" value="salvar_taxas">
                        <h5 class="fw-bold mb-3 mb-md-4 text-dark fs-6 fs-md-5"><i class="bi bi-percent text-primary"></i> Configuração de Taxas Administrativas (%)</h5>
                        
                        <div class="row g-3">
                            <div class="col-12 col-md-4">
                                <label for="taxa_credito" class="form-label fw-semibold text-muted small mb-1">Taxa Crédito (%)</label>
                                <div class="input-group">
                                    <input type="text" name="taxa_credito" id="taxa_credito" class="form-control" value="<?= number_format($taxaCredito, 2, ',', '.') ?>" required>
                                    <span class="input-group-text">%</span>
                                </div>
                            </div>
                            <div class="col-12 col-md-4">
                                <label for="taxa_debito" class="form-label fw-semibold text-muted small mb-1">Taxa Débito (%)</label>
                                <div class="input-group">
                                    <input type="text" name="taxa_debito" id="taxa_debito" class="form-control" value="<?= number_format($taxaDebito, 2, ',', '.') ?>" required>
                                    <span class="input-group-text">%</span>
                                </div>
                            </div>
                            <div class="col-12 col-md-4">
                                <label for="taxa_pix" class="form-label fw-semibold text-muted small mb-1">Taxa Pix (%)</label>
                                <div class="input-group">
                                    <input type="text" name="taxa_pix" id="taxa_pix" class="form-control" value="<?= number_format($taxaPix, 2, ',', '.') ?>" required>
                                    <span class="input-group-text">%</span>
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 d-grid d-md-flex justify-content-md-end">
                            <button type="submit" class="btn btn-premium px-4 py-2"><i class="bi bi-save2-fill me-1"></i> Salvar Taxas</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </div>

    <!-- MODAL LANÇAR DESPESA -->
    <div class="modal fade" id="modalLancar" tabindex="-1" aria-labelledby="modalLancarLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="FluxoCaixa.php">
                    <input type="hidden" name="action" value="lancar">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="modalLancarLabel">Lançar Nova Despesa</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="descricao" class="form-label text-muted">Descrição / Fornecedor <span class="text-danger">*</span></label>
                            <input type="text" name="descricao" id="descricao" class="form-control" placeholder="Ex: Fornecedor de Bebidas" required>
                        </div>
                        <div class="mb-3">
                            <label for="categoria" class="form-label text-muted">Categoria / Centro de Custo <span class="text-danger">*</span></label>
                            <select name="categoria" id="categoria" class="form-select" required>
                                <option value="Gastos Fixos">Gastos Fixos</option>
                                <option value="Aluguel">Aluguel</option>
                                <option value="Limpeza / Lavanderia">Limpeza / Lavanderia</option>
                                <option value="Cozinha">Cozinha</option>
                                <option value="Manutenção">Manutenção</option>
                                <option value="Frigobar / Reposição">Frigobar / Reposição</option>
                                <option value="Marketing / Divulgação">Marketing / Divulgação</option>
                                <option value="Impostos / Taxas">Impostos / Taxas</option>
                                <option value="Salários / Comissões">Salários / Comissões</option>
                                <option value="Outros">Outros</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="horario" class="form-label text-muted">Data/Hora do Lançamento <span class="text-danger">*</span></label>
                            <input type="datetime-local" name="horario" id="horario" class="form-control" value="<?= date('Y-m-d\TH:i') ?>" required>
                        </div>
                        <div class="row mb-3">
                            <div class="col-6">
                                <label for="valor" class="form-label text-muted">Valor (R$) <span class="text-danger">*</span></label>
                                <input type="text" name="valor" id="valor" class="form-control" inputmode="decimal" placeholder="0,00" required>
                            </div>
                            <div class="col-6">
                                <label for="formapagamento" class="form-label text-muted">Forma de Pagamento</label>
                                <select name="formapagamento" id="formapagamento" class="form-select">
                                    <option value="dinheiro">Dinheiro</option>
                                    <option value="pix">PIX</option>
                                    <option value="cartao">Cartão</option>
                                    <option value="outro">Outro</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="status" class="form-label text-muted">Status</label>
                            <select name="status" id="status" class="form-select">
                                <option value="pago">Pago / Quitado</option>
                                <option value="pendente">Pendente / Agendado</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-premium">Gravar Despesa</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL EDITAR DESPESA -->
    <div class="modal fade" id="modalEditar" tabindex="-1" aria-labelledby="modalEditarLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="FluxoCaixa.php">
                    <input type="hidden" name="action" value="editar">
                    <input type="hidden" name="id" id="edit_id">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="modalEditarLabel">Editar Despesa</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="edit_descricao" class="form-label text-muted">Descrição / Fornecedor <span class="text-danger">*</span></label>
                            <input type="text" name="descricao" id="edit_descricao" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="edit_categoria" class="form-label text-muted">Categoria / Centro de Custo <span class="text-danger">*</span></label>
                            <select name="categoria" id="edit_categoria" class="form-select" required>
                                <option value="Gastos Fixos">Gastos Fixos</option>
                                <option value="Aluguel">Aluguel</option>
                                <option value="Limpeza / Lavanderia">Limpeza / Lavanderia</option>
                                <option value="Cozinha">Cozinha</option>
                                <option value="Manutenção">Manutenção</option>
                                <option value="Frigobar / Reposição">Frigobar / Reposição</option>
                                <option value="Marketing / Divulgação">Marketing / Divulgação</option>
                                <option value="Impostos / Taxas">Impostos / Taxas</option>
                                <option value="Salários / Comissões">Salários / Comissões</option>
                                <option value="Outros">Outros</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="edit_horario" class="form-label text-muted">Data/Hora do Lançamento <span class="text-danger">*</span></label>
                            <input type="datetime-local" name="horario" id="edit_horario" class="form-control" required>
                        </div>
                        <div class="row mb-3">
                            <div class="col-6">
                                <label for="edit_valor" class="form-label text-muted">Valor (R$) <span class="text-danger">*</span></label>
                                <input type="text" name="valor" id="edit_valor" class="form-control" inputmode="decimal" required>
                            </div>
                            <div class="col-6">
                                <label for="edit_formapagamento" class="form-label text-muted">Forma de Pagamento</label>
                                <select name="formapagamento" id="edit_formapagamento" class="form-select">
                                    <option value="dinheiro">Dinheiro</option>
                                    <option value="pix">PIX</option>
                                    <option value="cartao">Cartão</option>
                                    <option value="outro">Outro</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="edit_status" class="form-label text-muted">Status</label>
                            <select name="status" id="edit_status" class="form-select">
                                <option value="pago">Pago / Quitado</option>
                                <option value="pendente">Pendente / Agendado</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-premium">Salvar Alterações</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL DE CONFIRMAÇÃO DE EXCLUSÃO -->
    <div class="modal fade" id="modalExcluir" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content">
                <form method="post" action="FluxoCaixa.php">
                    <input type="hidden" name="action" value="excluir">
                    <input type="hidden" name="id" id="delete_id">
                    <div class="modal-header">
                        <h6 class="modal-title fw-bold text-danger"><i class="bi bi-exclamation-triangle-fill"></i> Excluir Lançamento</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body text-center">
                        <p class="mb-0">Tem certeza que deseja excluir a despesa:</p>
                        <p class="fw-bold mt-1 text-warning" id="delete_desc"></p>
                        <p class="text-muted small">Essa exclusão será enviada para o banco local.</p>
                    </div>
                    <div class="modal-footer justify-content-center">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Não</button>
                        <button type="submit" class="btn btn-danger btn-sm">Confirmar Exclusão</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL DETALHES DA CATEGORIA (CLIQUE NO RESUMO) -->
    <div class="modal fade" id="modalCategoriaDetalhes" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h6 class="modal-title fw-bold mb-0" id="catModalTitulo">Lançamentos da Categoria</h6>
                        <small class="text-muted" id="catModalSubtitulo"></small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-0" id="catModalBody"></div>
                <div class="modal-footer justify-content-between">
                    <span class="fw-bold text-danger" id="catModalTotal"></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Menu Relatorios Include -->
    <?php include 'menu.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(function() {
            // Configurar datepicker do jQuery UI
            $("#data_inicio, #data_fim").datepicker({
                dateFormat: 'dd/mm/yy',
                dayNames: ['Domingo','Segunda','Terça','Quarta','Quinta','Sexta','Sábado'],
                dayNamesMin: ['D','S','T','Q','Q','S','S','D'],
                dayNamesShort: ['Dom','Seg','Ter','Qua','Qui','Sexta','Sáb','Dom'],
                monthNames: ['Janeiro','Fevereiro','Março','Abril','Maio','Junho','Julho','Agosto','Setembro','Outubro','Novembro','Dezembro'],
                monthNamesShort: ['Jan','Fev','Mar','Abr','Mai','Jun','Jul','Ago','Set','Out','Nov','Dez'],
                nextText: 'Próximo',
                prevText: 'Anterior'
            });

            function carregarFluxoAjax() {
                const form = document.getElementById('formFiltroFluxo');
                const btn = form.querySelector('button[type="submit"]');
                const kpis = document.getElementById('fluxo-kpis');
                const tabs = document.getElementById('fluxoTabs');
                const content = document.getElementById('fluxoTabsContent');
                const activeTabBtn = tabs.querySelector('.nav-link.active');
                const activeTabId = activeTabBtn ? activeTabBtn.id : 'resumo-tab';

                kpis.style.opacity = '0.45';
                content.style.opacity = '0.45';
                if (btn) {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Carregando...';
                }

                fetch('FluxoCaixa.php', { method: 'POST', body: new FormData(form) })
                    .then(r => r.text())
                    .then(html => {
                        const doc = new DOMParser().parseFromString(html, 'text/html');
                        const novoKpis = doc.getElementById('fluxo-kpis');
                        const novoTabs = doc.getElementById('fluxoTabs');
                        const novoContent = doc.getElementById('fluxoTabsContent');
                        if (novoKpis) kpis.innerHTML = novoKpis.innerHTML;
                        if (novoTabs) tabs.innerHTML = novoTabs.innerHTML;
                        if (novoContent) content.innerHTML = novoContent.innerHTML;

                        // Restaura a aba que o usuário estava visualizando
                        const restoredBtn = document.getElementById(activeTabId);
                        if (restoredBtn) {
                            new bootstrap.Tab(restoredBtn).show();
                        }
                    })
                    .catch(() => alert('Erro ao atualizar Fluxo de Caixa.'))
                    .finally(() => {
                        kpis.style.opacity = '1';
                        content.style.opacity = '1';
                        if (btn) {
                            btn.disabled = false;
                            btn.innerHTML = '<i class="bi bi-funnel-fill me-1"></i> Filtrar';
                        }
                    });
            }

            // Mostrar/ocultar inputs do período personalizado e atualizar via AJAX automaticamente
            $('#period').on('change', function() {
                if ($(this).val() == 'custom') {
                    $('#custom_period').css('display', 'flex');
                } else {
                    $('#custom_period').hide();
                    carregarFluxoAjax();
                }
            });

            $('#formFiltroFluxo').on('submit', function(e) {
                e.preventDefault();
                carregarFluxoAjax();
            });
        });

        function abrirModalEdicao(mov) {
            $('#edit_id').val(mov.id);
            $('#edit_descricao').val(mov.descricao);
            $('#edit_categoria').val(mov.categoria);
            // Formatar valor para ponto decimal nos inputs de edição
            $('#edit_valor').val(parseFloat(mov.valor).toFixed(2));
            $('#edit_formapagamento').val(mov.formapagamento.toLowerCase());
            $('#edit_status').val(mov.status.toLowerCase());
            if (mov.data) {
                var dt = mov.data.replace(' ', 'T').substring(0, 16);
                $('#edit_horario').val(dt);
            }
            
            var editModal = new bootstrap.Modal(document.getElementById('modalEditar'));
            editModal.show();
        }

        function confirmarExclusao(id, descricao) {
            $('#delete_id').val(id);
            $('#delete_desc').text(descricao);
            
            var deleteModal = new bootstrap.Modal(document.getElementById('modalExcluir'));
            deleteModal.show();
        }

        function escHtmlCat(s) {
            return String(s ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m]));
        }

        function fmtBrlCat(v) {
            return (Number(v) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function fmtDataBrCat(dtStr) {
            if (!dtStr) return '-';
            const p = String(dtStr).split(/[- :]/);
            if (p.length < 3) return dtStr;
            const hora = (p.length >= 5) ? ` ${p[3]}:${p[4]}` : '';
            return `${p[2]}/${p[1]}/${p[0]}${hora}`;
        }

        let catModalListaAtual = [];
        function abrirModalCategoria(categoria) {
            const scriptEl = document.getElementById('fluxo-cat-data');
            let mapa = {};
            if (scriptEl) {
                try { mapa = JSON.parse(scriptEl.textContent || '{}'); } catch (_) {}
            }
            const itens = (mapa[categoria] || []).slice().sort((a, b) => String(b.data || '').localeCompare(String(a.data || '')));
            catModalListaAtual = itens;
            const total = itens.reduce((s, x) => s + (Number(x.valor) || 0), 0);

            document.getElementById('catModalTitulo').innerHTML =
                `<i class="bi bi-list-ul text-primary me-1"></i> ${escHtmlCat(categoria.toUpperCase())}`;
            document.getElementById('catModalSubtitulo').textContent =
                `${itens.length} lançamento(s) no período selecionado`;
            document.getElementById('catModalTotal').textContent =
                `Total: - R$ ${fmtBrlCat(total)}`;

            const body = document.getElementById('catModalBody');
            if (!itens.length) {
                body.innerHTML = '<div class="text-center text-muted py-4">Nenhum lançamento encontrado nesta categoria.</div>';
            } else {
                body.innerHTML = `
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Data</th>
                                    <th>Descrição</th>
                                    <th>Pgto</th>
                                    <th class="text-end">Valor</th>
                                    <th class="text-end pe-3">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${itens.map((m, idx) => `
                                    <tr>
                                        <td class="ps-3 small text-nowrap text-muted">${escHtmlCat(fmtDataBrCat(m.data))}</td>
                                        <td class="fw-medium">${escHtmlCat(m.descricao)}</td>
                                        <td><span class="badge bg-secondary-subtle text-secondary-emphasis text-uppercase">${escHtmlCat(m.formapagamento || '-')}</span></td>
                                        <td class="text-end fw-semibold text-danger text-nowrap">- R$ ${fmtBrlCat(m.valor)}</td>
                                        <td class="text-end pe-3 text-nowrap">
                                            ${m.bloqueado
                                                ? '<span class="text-muted small"><i class="bi bi-lock-fill"></i></span>'
                                                : `<button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 me-1" onclick="editarDoModalCat(${idx})" title="Editar"><i class="bi bi-pencil-square"></i></button>
                                                   <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="excluirDoModalCat(${idx})" title="Excluir"><i class="bi bi-trash-fill"></i></button>`}
                                        </td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>`;
            }

            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCategoriaDetalhes')).show();
        }

        function editarDoModalCat(idx) {
            const mov = catModalListaAtual[idx];
            if (!mov) return;
            const inst = bootstrap.Modal.getInstance(document.getElementById('modalCategoriaDetalhes'));
            if (inst) inst.hide();
            setTimeout(() => abrirModalEdicao(mov), 200);
        }

        function excluirDoModalCat(idx) {
            const mov = catModalListaAtual[idx];
            if (!mov) return;
            const inst = bootstrap.Modal.getInstance(document.getElementById('modalCategoriaDetalhes'));
            if (inst) inst.hide();
            setTimeout(() => confirmarExclusao(mov.id, mov.descricao), 200);
        }
    </script>
</body>
</html>
