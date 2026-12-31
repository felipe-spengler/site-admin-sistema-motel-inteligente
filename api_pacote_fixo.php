<?php
date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');

if (!isset($_COOKIE['usuario_cargo']) || !isset($_COOKIE['usuario_filial'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'erro' => 'Sessão expirada. Faça login novamente.']);
    exit();
}

$cargo = strtolower(trim($_COOKIE['usuario_cargo']));
$filial = strtolower(trim($_COOKIE['usuario_filial']));
$aprovador = strtolower(trim($_COOKIE['usuario_login'] ?? $_COOKIE['usuario_nome'] ?? 'admin'));

if (!in_array($cargo, ['admin', 'gerente'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'erro' => 'Apenas Admin ou Gerente podem aprovar ou recusar Pacote Fixo.']);
    exit();
}

switch ($filial) {
    case "abelardo": include 'conexaoAbelardo.php'; break;
    case "toledo": include 'conexao2.php'; break;
    case "xanxere": include 'conexaoXanxere.php'; break;
    case "venus": include 'conexaoVenus.php'; break;
    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Filial inválida.']);
        exit();
}

include_once 'mqtt_helper.php';

$conexao = conectarAoBanco();
if (!$conexao) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Falha ao conectar ao banco de dados.']);
    exit();
}

// Verifica se as colunas pacote_* existem (com try/catch seguro para PHP 8+)
try {
    $resCol = $conexao->query("SHOW COLUMNS FROM registralocado LIKE 'pacote_status'");
    if (!$resCol || $resCol->num_rows === 0) {
        echo json_encode(['ok' => true, 'pendentes' => []]);
        $conexao->close();
        exit();
    }
    $resLimCol = $conexao->query("SHOW COLUMNS FROM registralocado LIKE 'pacote_limite_saida'");
    $temColLimite = ($resLimCol && $resLimCol->num_rows > 0);
} catch (\Throwable $e) {
    echo json_encode(['ok' => true, 'pendentes' => []]);
    $conexao->close();
    exit();
}
$exprLimite = $temColLimite ? "l.pacote_limite_saida" : "NULL";

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sql = "
        SELECT
            l.idlocacao,
            l.numquarto,
            COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipoquarto,
            l.horainicio,
            l.pacote_valor_fixo,
            l.pacote_motivo,
            l.pacote_solicitado_por,
            {$exprLimite} AS pacote_limite_saida,
            COALESCE((
                SELECT MAX(pq.valor) FROM periodos_quarto pq
                WHERE pq.numeroquarto = l.numquarto AND pq.is_pernoite = 1
            ), q.pernoitequarto, 0) AS valor_pernoite
        FROM registralocado l
        LEFT JOIN quartos q ON q.numeroquarto = l.numquarto
        WHERE l.horafim IS NULL AND l.pacote_status = 'PENDENTE'
        ORDER BY l.horainicio DESC
    ";
    $pendentes = [];
    $res = @$conexao->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $pendentes[] = [
                'idlocacao' => (int)$row['idlocacao'],
                'numquarto' => (int)$row['numquarto'],
                'tipoquarto' => $row['tipoquarto'],
                'horainicio' => !empty($row['horainicio']) ? date('d/m H:i', strtotime($row['horainicio'])) : '',
                'limite_saida' => !empty($row['pacote_limite_saida']) ? date('d/m \à\s H:i', strtotime($row['pacote_limite_saida'])) : '',
                'valor_fixo' => round((float)$row['pacote_valor_fixo'], 2),
                'valor_pernoite' => round((float)$row['valor_pernoite'], 2),
                'motivo' => (string)($row['pacote_motivo'] ?? 'Pacote Fixo'),
                'solicitado_por' => (string)($row['pacote_solicitado_por'] ?? 'operador'),
            ];
        }
    }
    echo json_encode(['ok' => true, 'pendentes' => $pendentes], JSON_UNESCAPED_UNICODE);
    $conexao->close();
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = trim((string)($_POST['acao'] ?? ''));
    $idLoc = (int)($_POST['idlocacao'] ?? 0);
    if ($idLoc <= 0 || !in_array($acao, ['aprovar', 'recusar'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'erro' => 'Parâmetros inválidos.']);
        $conexao->close();
        exit();
    }

    if ($acao === 'aprovar') {
        $valor = round((float)str_replace(',', '.', (string)($_POST['valor'] ?? '0')), 2);
        if ($valor <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'erro' => 'Informe um valor válido maior que zero.']);
            $conexao->close();
            exit();
        }

        // Valida regra antifraude: valor do Pacote Fixo deve ser maior que o pernoite da suíte
        $stmtP = $conexao->prepare("
            SELECT l.numquarto,
                   COALESCE((SELECT MAX(pq.valor) FROM periodos_quarto pq WHERE pq.numeroquarto = l.numquarto AND pq.is_pernoite = 1), q.pernoitequarto, 0) AS vp
            FROM registralocado l
            LEFT JOIN quartos q ON q.numeroquarto = l.numquarto
            WHERE l.idlocacao = ?
        ");
        $valorPernoite = 0.0;
        if ($stmtP) {
            $stmtP->bind_param("i", $idLoc);
            $stmtP->execute();
            $rp = $stmtP->get_result()->fetch_assoc();
            if ($rp) $valorPernoite = (float)$rp['vp'];
            $stmtP->close();
        }
        if ($valorPernoite > 0 && $valor <= $valorPernoite) {
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'erro' => 'O Pacote Fixo precisa ser maior que o pernoite desta suíte (R$ ' . number_format($valorPernoite, 2, ',', '.') . ').'
            ], JSON_UNESCAPED_UNICODE);
            $conexao->close();
            exit();
        }

        $stmt = $conexao->prepare("
            UPDATE registralocado
            SET pacote_status = 'APROVADO', pacote_valor_fixo = ?, pacote_aprovado_por = ?, pacote_aprovado_em = NOW()
            WHERE idlocacao = ?
        ");
        $stmt->bind_param("dsi", $valor, $aprovador, $idLoc);
        $stmt->execute();
        $stmt->close();

        // Envia MQTT para o Java da recepção aplicar imediatamente no banco local e na tela
        $payload = json_encode([
            'idlocacao' => $idLoc,
            'valor' => $valor,
            'diarias' => 1,
            'aprovador' => $aprovador
        ]);
        publicarComandoMqtt($filial, "aprovar_pacote " . $payload);

        echo json_encode(['ok' => true, 'mensagem' => 'Pacote Fixo aprovado e enviado para a recepção!']);
    } else {
        $stmt = $conexao->prepare("
            UPDATE registralocado
            SET pacote_status = 'RECUSADO', pacote_aprovado_por = ?, pacote_aprovado_em = NOW()
            WHERE idlocacao = ?
        ");
        $stmt->bind_param("si", $aprovador, $idLoc);
        $stmt->execute();
        $stmt->close();

        $payload = json_encode([
            'idlocacao' => $idLoc,
            'aprovador' => $aprovador
        ]);
        publicarComandoMqtt($filial, "recusar_pacote " . $payload);

        echo json_encode(['ok' => true, 'mensagem' => 'Solicitação recusada e notificada à recepção.']);
    }

    $conexao->close();
    exit();
}
