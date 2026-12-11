<?php
date_default_timezone_set('America/Sao_Paulo');

function obterIdCaixaMesAtual($conexao) {
    $primeiroDia = date('Y-m-01') . ' 00:00:00';
    $ultimoDia = date('Y-m-t') . ' 23:59:59';

    $sql = "SELECT id FROM caixa WHERE horaabre >= '$primeiroDia' AND horaabre <= '$ultimoDia'";
    $result = $conexao->query($sql);

    if ($result) {
        $idCaixas = array();
        while ($row = $result->fetch_assoc()) {
            $idCaixas[] = (int)$row['id'];
        }
        $result->free();
        return $idCaixas;
    }
    return array();
}

function obterTotalLocacoes($conexao, $idCaixasMesAtual) {
    if (empty($idCaixasMesAtual)) {
        return 0;
    }

    $ids = implode(",", array_map('intval', $idCaixasMesAtual));
    $sql = "SELECT COUNT(*) AS totalLocacoes FROM registralocado WHERE idcaixaatual IN ($ids)";
    $result = $conexao->query($sql);

    if ($result) {
        $row = $result->fetch_assoc();
        $totalLocacoes = ($row['totalLocacoes'] != null) ? (int)$row['totalLocacoes'] : 0;
        $result->free();
        return $totalLocacoes;
    }
    return 0;
}

function calcularMedias($conexao, $idCaixasMesAtual) {
    if (empty($idCaixasMesAtual)) {
        return array(
            "mediaValorConsumo" => 0,
            "mediaValorQuarto" => 0,
            "ticketMedioLocacoes" => 0,
            "totalFaturado" => 0,
            "totalQuartos" => 0,
            "totalConsumo" => 0,
            "totalAvulsas" => 0
        );
    }

    $ids = implode(",", array_map('intval', $idCaixasMesAtual));
    $consulta = "SELECT COUNT(*) AS qtd, COALESCE(SUM(valorconsumo), 0) AS sumConsumo, COALESCE(SUM(valorquarto), 0) AS sumQuarto FROM registralocado WHERE idcaixaatual IN ($ids)";
    $resultado = $conexao->query($consulta);

    $somaValorConsumo = 0.0;
    $somaValorQuarto = 0.0;
    $numRegistros = 0;

    if ($resultado && $row = $resultado->fetch_assoc()) {
        $numRegistros = (int)$row['qtd'];
        $somaValorConsumo = (float)$row['sumConsumo'];
        $somaValorQuarto = (float)$row['sumQuarto'];
        $resultado->free();
    }

    // Inclui vendas avulsas do mês (excluindo adiantamentos)
    $totalAvulsas = 0.0;
    $resAv = @$conexao->query("SELECT COALESCE(SUM(valortotal), 0) AS total FROM vendas_avulsas WHERE idcaixa IN ($ids) AND COALESCE(tipo, '') != 'adiantamento'");
    if ($resAv && $rowAv = $resAv->fetch_assoc()) {
        $totalAvulsas = (float)$rowAv['total'];
        $resAv->free();
    }

    $somaConsumoTotal = $somaValorConsumo + $totalAvulsas;
    $totalFaturado = $somaValorQuarto + $somaConsumoTotal;

    if ($numRegistros > 0) {
        $mediaValorConsumo = $somaConsumoTotal / $numRegistros;
        $mediaValorQuarto = $somaValorQuarto / $numRegistros;
        $ticketMedioLocacoes = $totalFaturado / $numRegistros;
    } else {
        $mediaValorConsumo = 0;
        $mediaValorQuarto = 0;
        $ticketMedioLocacoes = 0;
    }

    return array(
        "mediaValorConsumo" => $mediaValorConsumo,
        "mediaValorQuarto" => $mediaValorQuarto,
        "ticketMedioLocacoes" => $ticketMedioLocacoes,
        "totalFaturado" => $totalFaturado,
        "totalQuartos" => $somaValorQuarto,
        "totalConsumo" => $somaConsumoTotal,
        "totalAvulsas" => $totalAvulsas
    );
}

function respostaPadraoErro() {
    return array(
        "mediaValorConsumo" => 0,
        "mediaValorQuarto" => 0,
        "ticketMedioLocacoes" => 0
    );
}

function carregarDadosCaixa() {
    $conexao = conectarAoBanco();

    if ($conexao === null) {
        return array(
            "erro" => true,
            "mensagem" => "Erro na conexão com o banco de dados."
        );
    }

    $idCaixasMesAtual = obterIdCaixaMesAtual($conexao);
    $quantidadeCaixas = count($idCaixasMesAtual);

    $diaAtual = max(1, (int)date('j'));
    $diasNoMes = (int)date('t');

    $numLocacoes = obterTotalLocacoes($conexao, $idCaixasMesAtual);
    $mediaLocacoes = $numLocacoes / $diaAtual;
    $previsaoLocacoes = $mediaLocacoes * $diasNoMes;

    $medias = calcularMedias($conexao, $idCaixasMesAtual);
    $faturamentoAtual = $medias["totalFaturado"];
    $mediaFaturamento = $faturamentoAtual / $diaAtual;
    $previsaoFaturamento = $mediaFaturamento * $diasNoMes;

    $conexao->close();

    return array(
        "mediaConsumo" => $medias["mediaValorConsumo"],
        "mediaQuartos" => $medias["mediaValorQuarto"],
        "ticketMedio" => $medias["ticketMedioLocacoes"],
        "medDiariaValor" => $mediaFaturamento,
        "medDiariaNum" => $mediaLocacoes,
        "prevLoca" => $previsaoLocacoes,
        "prevFatura" => $previsaoFaturamento,
        "faturamentoAtual" => $faturamentoAtual,
        "totalQuartosValor" => $medias["totalQuartos"],
        "totalConsumoValor" => $medias["totalConsumo"],
        "numLocacoes" => $numLocacoes,
        "quantidadeCaixas" => $quantidadeCaixas,
        "diaAtual" => $diaAtual,
        "diasNoMes" => $diasNoMes,
        "atualizadoEm" => date('H:i:s')
    );
}
?>
