<?php
// api/webhook_vitrine.php — Receptor oficial de Webhook PIX (Mercado Pago & Ton/Stone/Pagar.me)
date_default_timezone_set('America/Sao_Paulo');
require_once __DIR__ . '/../vitrine_helper.php';

$filial = strtolower(trim((string)($_GET['filial'] ?? '')));
$gateway = strtolower(trim((string)($_GET['gateway'] ?? '')));
$secretRecebido = trim((string)($_GET['secret'] ?? ''));
$raw = file_get_contents('php://input');

@file_put_contents(
    __DIR__ . '/webhook_vitrine.log',
    date('Y-m-d H:i:s') . " [filial={$filial} gw={$gateway}] RAW: " . substr($raw, 0, 1200) . "\n",
    FILE_APPEND
);

if ($filial === '' || !in_array($gateway, ['mercadopago', 'ton_stone'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'Parâmetros filial/gateway inválidos']);
    exit;
}

$conexao = vitrineConectarFilial($filial);
if (!$conexao || $conexao->connect_error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro DB']);
    exit;
}

vitrineGarantirTabelas($conexao);
$cfg = vitrineCarregarConfig($conexao, $filial);

// Valida secret se configurado na unidade
if (!empty($cfg['webhook_secret']) && !hash_equals((string)$cfg['webhook_secret'], $secretRecebido)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'erro' => 'Secret inválido']);
    $conexao->close();
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(200);
    echo 'OK';
    $conexao->close();
    exit;
}

$txid = '';
$codigoRef = '';

if ($gateway === 'mercadopago') {
    $type = $data['type'] ?? ($data['topic'] ?? '');
    if ($type === 'payment' || isset($data['data']['id'])) {
        $txid = (string)($data['data']['id'] ?? ($_GET['id'] ?? ''));
    }
} elseif ($gateway === 'ton_stone') {
    // Suporta Pagar.me v5 (`order.paid`, `charge.paid`) e Stone OpenBank (`txid`)
    if (!empty($data['data']['id'])) {
        $txid = (string)$data['data']['id'];
        if (!empty($data['data']['order']['id'])) {
            $txid = (string)$data['data']['order']['id'];
        }
        $codigoRef = (string)($data['data']['code'] ?? ($data['data']['order']['code'] ?? ''));
    } elseif (!empty($data['txid'])) {
        $txid = (string)$data['txid'];
    } elseif (!empty($data['pix'][0]['txid'])) {
        $txid = (string)$data['pix'][0]['txid'];
    }
}

if ($txid !== '' || $codigoRef !== '') {
    // Revalida o status REAL diretamente na API do gateway (nunca confia apenas no POST!)
    $statusReal = $txid !== '' ? vitrineConsultarStatusPixGateway($cfg, $gateway, $txid) : 'pending';

    if ($statusReal === 'approved') {
        $stmt = $conexao->prepare("SELECT id, valor_pix FROM vitrine_reservas WHERE (pix_txid = ? AND ? != '') OR (codigo = ? AND ? != '') ORDER BY id DESC LIMIT 1");
        $stmt->bind_param("ssss", $txid, $txid, $codigoRef, $codigoRef);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();

        if ($row) {
            vitrineConfirmarReservaNoErp($conexao, $filial, (int)$row['id'], (float)$row['valor_pix']);
            @file_put_contents(__DIR__ . '/webhook_vitrine.log', date('Y-m-d H:i:s') . " [CONFIRMADO] reservaId={$row['id']} txid={$txid}\n", FILE_APPEND);
        }
    }
}

$conexao->close();
http_response_code(200);
echo 'OK';
