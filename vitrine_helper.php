<?php
date_default_timezone_set('America/Sao_Paulo');

function vitrineConectarFilial($filial) {
    $filial = strtolower(trim((string)$filial));
    $baseDir = __DIR__;
    switch ($filial) {
        case 'abelardo': require_once $baseDir . '/conexaoAbelardo.php'; break;
        case 'toledo':   require_once $baseDir . '/conexao2.php'; break;
        case 'xanxere':  require_once $baseDir . '/conexaoXanxere.php'; break;
        case 'venus':    require_once $baseDir . '/conexaoVenus.php'; break;
        default: return null;
    }
    if (function_exists('conectarAoBanco')) {
        return conectarAoBanco();
    }
    return null;
}

function vitrineAdicionarColunasFaltantes($conexao, $tabela, array $colunas) {
    $existentes = [];
    try {
        $res = $conexao->query("SHOW COLUMNS FROM `$tabela`");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $existentes[strtolower($r['Field'])] = true;
            }
        }
    } catch (\Throwable $e) {
        return;
    }

    foreach ($colunas as $nomeCol => $defSql) {
        if (!isset($existentes[strtolower($nomeCol)])) {
            try {
                $conexao->query("ALTER TABLE `$tabela` ADD COLUMN `$nomeCol` $defSql");
            } catch (\Throwable $e) {
                // Ignora caso outro request paralelo já tenha criado a coluna
            }
        }
    }
}

function vitrineGarantirTabelas($conexao) {
    try {
        $conexao->query("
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
                pix_gateway VARCHAR(30) DEFAULT 'nenhum',
                pix_modo_cobranca VARCHAR(25) DEFAULT 'integral',
                pix_valor_sinal DECIMAL(10,2) DEFAULT 0.00,
                mp_access_token VARCHAR(255) DEFAULT '',
                ton_provedor VARCHAR(30) DEFAULT 'pagarme_v5',
                ton_api_token VARCHAR(300) DEFAULT '',
                ton_account_id VARCHAR(120) DEFAULT '',
                ton_chave_pix VARCHAR(120) DEFAULT '',
                webhook_secret VARCHAR(80) DEFAULT '',
                atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB
        ");
    } catch (\Throwable $e) {}

    // Migração segura (PHP 8.1+): só executa ALTER TABLE para colunas que ainda não existem
    vitrineAdicionarColunasFaltantes($conexao, 'vitrine_config', [
        'pix_gateway'       => "VARCHAR(30) DEFAULT 'nenhum'",
        'pix_modo_cobranca' => "VARCHAR(25) DEFAULT 'integral'",
        'pix_valor_sinal'   => "DECIMAL(10,2) DEFAULT 0.00",
        'mp_access_token'   => "VARCHAR(255) DEFAULT ''",
        'ton_provedor'      => "VARCHAR(30) DEFAULT 'pagarme_v5'",
        'ton_api_token'     => "VARCHAR(300) DEFAULT ''",
        'ton_account_id'    => "VARCHAR(120) DEFAULT ''",
        'ton_chave_pix'     => "VARCHAR(120) DEFAULT ''",
        'webhook_secret'    => "VARCHAR(80) DEFAULT ''"
    ]);

    try {
        $conexao->query("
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
    } catch (\Throwable $e) {}

    try {
        $conexao->query("
            CREATE TABLE IF NOT EXISTS vitrine_reservas (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                codigo VARCHAR(20) NOT NULL,
                tipoquarto VARCHAR(80) NOT NULL,
                numero_quarto INT NOT NULL,
                periodo VARCHAR(80) DEFAULT NULL,
                valor_estimado DECIMAL(10,2) DEFAULT 0.00,
                valor_pix DECIMAL(10,2) DEFAULT 0.00,
                cliente_nome VARCHAR(100) DEFAULT NULL,
                cliente_telefone VARCHAR(30) DEFAULT NULL,
                data_entrada DATE DEFAULT NULL,
                horario_entrada TIME DEFAULT NULL,
                duracao_min INT DEFAULT 120,
                data_hora_entrada DATETIME DEFAULT NULL,
                data_hora_fim DATETIME DEFAULT NULL,
                pix_gateway VARCHAR(30) DEFAULT 'nenhum',
                pix_txid VARCHAR(120) DEFAULT NULL,
                pix_qr_code TEXT DEFAULT NULL,
                pix_qr_base64 LONGTEXT DEFAULT NULL,
                pix_status VARCHAR(30) DEFAULT 'nao_exigido',
                erp_reserva_id INT DEFAULT NULL,
                pago_em DATETIME DEFAULT NULL,
                criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expira_em DATETIME NOT NULL,
                status VARCHAR(25) DEFAULT 'ativa',
                INDEX idx_vres_codigo (codigo),
                INDEX idx_vres_txid (pix_txid),
                INDEX idx_vres_janela (data_hora_entrada, data_hora_fim)
            ) ENGINE=InnoDB
        ");
    } catch (\Throwable $e) {}

    vitrineAdicionarColunasFaltantes($conexao, 'vitrine_reservas', [
        'valor_pix'         => "DECIMAL(10,2) DEFAULT 0.00",
        'data_entrada'      => "DATE DEFAULT NULL",
        'horario_entrada'   => "TIME DEFAULT NULL",
        'duracao_min'       => "INT DEFAULT 120",
        'data_hora_entrada' => "DATETIME DEFAULT NULL",
        'data_hora_fim'     => "DATETIME DEFAULT NULL",
        'pix_gateway'       => "VARCHAR(30) DEFAULT 'nenhum'",
        'pix_txid'          => "VARCHAR(120) DEFAULT NULL",
        'pix_qr_code'       => "TEXT DEFAULT NULL",
        'pix_qr_base64'     => "LONGTEXT DEFAULT NULL",
        'pix_status'        => "VARCHAR(30) DEFAULT 'nao_exigido'",
        'erp_reserva_id'    => "INT DEFAULT NULL",
        'pago_em'           => "DATETIME DEFAULT NULL"
    ]);
}

function vitrineCarregarConfig($conexao, $filial) {
    $nomesPadrao = [
        'toledo' => 'Motel Toledo',
        'abelardo' => 'Motel Abelardo',
        'xanxere' => 'Motel Xanxerê',
        'venus' => 'Motel Vênus'
    ];
    $cfg = [
        'nome_exibicao' => $nomesPadrao[$filial] ?? ('Motel ' . ucfirst($filial)),
        'slogan' => 'Conforto, discrição e privacidade 24 horas',
        'whatsapp' => '',
        'endereco' => '',
        'maps_url' => '',
        'capa_url' => '',
        'cor_destaque' => '#e11d48',
        'tempo_reserva_min' => 30,
        'reservas_ativas' => 1,
        'pix_gateway' => 'nenhum',
        'pix_modo_cobranca' => 'integral',
        'pix_valor_sinal' => 0.0,
        'mp_access_token' => '',
        'ton_provedor' => 'pagarme_v5',
        'ton_api_token' => '',
        'ton_account_id' => '',
        'ton_chave_pix' => '',
        'webhook_secret' => ''
    ];

    $res = @$conexao->query("SELECT * FROM vitrine_config WHERE id = 1 LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        foreach ($cfg as $k => $v) {
            if (array_key_exists($k, $row) && $row[$k] !== null && $row[$k] !== '') {
                $cfg[$k] = $row[$k];
            }
        }
        $cfg['reservas_ativas'] = (int)$row['reservas_ativas'];
        $cfg['tempo_reserva_min'] = max(10, (int)($row['tempo_reserva_min'] ?: 30));
        $cfg['pix_valor_sinal'] = (float)($row['pix_valor_sinal'] ?? 0);
    }

    // Garante um secret aleatório persistido para proteger o webhook
    if (empty($cfg['webhook_secret'])) {
        $novoSecret = bin2hex(random_bytes(12));
        $cfg['webhook_secret'] = $novoSecret;
        $stmt = @$conexao->prepare("INSERT INTO vitrine_config (id, nome_exibicao, webhook_secret) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE webhook_secret = IF(COALESCE(webhook_secret,'')='', VALUES(webhook_secret), webhook_secret)");
        if ($stmt) {
            $stmt->bind_param("ss", $cfg['nome_exibicao'], $novoSecret);
            @$stmt->execute();
            $stmt->close();
        }
    }

    return $cfg;
}

function vitrinePixHabilitado($cfg) {
    $gw = $cfg['pix_gateway'] ?? 'nenhum';
    if ($gw === 'mercadopago') {
        return !empty(trim((string)($cfg['mp_access_token'] ?? '')));
    }
    if ($gw === 'ton_stone') {
        $token = trim((string)($cfg['ton_api_token'] ?? ''));
        if ($token === '') return false;
        $prov = $cfg['ton_provedor'] ?? 'pagarme_v5';
        if ($prov === 'stone_openbank') {
            return !empty(trim((string)($cfg['ton_account_id'] ?? '')))
                && !empty(trim((string)($cfg['ton_chave_pix'] ?? '')));
        }
        return true;
    }
    return false;
}

function vitrineCalcularValorPix($cfg, $valorPeriodo) {
    $gw = $cfg['pix_gateway'] ?? 'nenhum';
    if ($gw === 'nenhum') return 0.0;
    $modo = $cfg['pix_modo_cobranca'] ?? 'integral';
    $sinal = (float)($cfg['pix_valor_sinal'] ?? 0);
    if ($modo === 'sinal_fixo' && $sinal > 0) {
        return round(min($valorPeriodo > 0 ? $valorPeriodo : $sinal, $sinal), 2);
    }
    if ($modo === 'sinal_percentual' && $sinal > 0) {
        $pct = min(100, max(1, $sinal));
        return round(($valorPeriodo * $pct) / 100, 2);
    }
    return round($valorPeriodo, 2);
}

/**
 * Expira reservas com PIX pendente vencido e verifica disponibilidade real
 * cruzando `quartos`, `status`, `registralocado`, `reservas` (ERP) e `vitrine_reservas`.
 */
function vitrineEncontrarSuiteDisponivel($conexao, $tipoquarto, $tsInicio, $duracaoMin = 120) {
    // 1. Expira reservas PIX abandonadas
    @$conexao->query("UPDATE vitrine_reservas SET status = 'expirada', pix_status = 'expired' WHERE status = 'aguardando_pix' AND expira_em < NOW()");

    $duracaoMin = max(60, (int)$duracaoMin);
    $bufferLimpezaSeg = 30 * 60; // 30 min de giro/limpeza entre reservas
    $tsFim = $tsInicio + ($duracaoMin * 60) + $bufferLimpezaSeg;
    $ehAgora = ($tsInicio <= (time() + 2 * 3600));

    // 2. Busca todas as suítes da categoria
    $stmt = $conexao->prepare("
        SELECT q.numeroquarto, s.atualquarto,
               (SELECT COUNT(*) FROM registralocado r WHERE r.numquarto = q.numeroquarto AND r.horafim IS NULL) AS tem_locacao_aberta
        FROM quartos q
        LEFT JOIN status s ON s.numeroquarto = q.numeroquarto
        WHERE LOWER(TRIM(q.tipoquarto)) = LOWER(TRIM(?))
        ORDER BY q.numeroquarto ASC
    ");
    $stmt->bind_param("s", $tipoquarto);
    $stmt->execute();
    $resQ = $stmt->get_result();
    $candidatas = [];
    while ($row = $resQ->fetch_assoc()) {
        $nq = (int)$row['numeroquarto'];
        if ($ehAgora) {
            if (strtolower(trim((string)$row['atualquarto'])) !== 'livre') continue;
            if ((int)$row['tem_locacao_aberta'] > 0) continue;
        }
        $candidatas[] = $nq;
    }
    $stmt->close();

    if (empty($candidatas)) {
        return ['disponivel' => false, 'qtd_disponiveis' => 0, 'numero_quarto' => null, 'motivo' => 'Nenhuma suíte livre nesta categoria para o horário escolhido.'];
    }

    $idsIn = implode(',', $candidatas);
    $ocupadasNoHorario = [];

    // 3. Verifica conflito na tabela `reservas` do ERP Java (todas as reservas manuais + online confirmadas)
    $dataMin = date('Y-m-d', $tsInicio - 86400);
    $dataMax = date('Y-m-d', $tsFim + 86400);
    $sqlErp = "
        SELECT CAST(numero_quarto AS UNSIGNED) AS nq, data_entrada, horario_entrada, tempo_permanencia
        FROM reservas
        WHERE CAST(numero_quarto AS UNSIGNED) IN ($idsIn)
          AND data_entrada BETWEEN '$dataMin' AND '$dataMax'
    ";
    try {
        $resErp = $conexao->query($sqlErp);
        if ($resErp) {
            while ($rr = $resErp->fetch_assoc()) {
                $nq = (int)$rr['nq'];
                $rIni = strtotime($rr['data_entrada'] . ' ' . $rr['horario_entrada']);
                if (!$rIni) continue;
                $rDur = (stripos((string)$rr['tempo_permanencia'], 'pernoite') !== false) ? (12 * 3600) : (3 * 3600);
                $rFim = $rIni + $rDur + $bufferLimpezaSeg;
                if ($tsInicio < $rFim && $tsFim > $rIni) {
                    $ocupadasNoHorario[$nq] = true;
                }
            }
        }
    } catch (\Throwable $e) {}

    // 4. Verifica conflito em `vitrine_reservas` (ativas e aguardando_pix ainda não expiradas)
    $sqlVit = "
        SELECT numero_quarto, COALESCE(data_hora_entrada, criado_em) AS dt_ini,
               COALESCE(data_hora_fim, DATE_ADD(COALESCE(data_hora_entrada, criado_em), INTERVAL COALESCE(duracao_min, 120) MINUTE)) AS dt_fim
        FROM vitrine_reservas
        WHERE numero_quarto IN ($idsIn)
          AND status IN ('ativa', 'aguardando_pix')
          AND (status = 'ativa' OR expira_em >= NOW())
    ";
    try {
        $resVit = $conexao->query($sqlVit);
        if ($resVit) {
            while ($rv = $resVit->fetch_assoc()) {
                $nq = (int)$rv['numero_quarto'];
                $vIni = strtotime($rv['dt_ini']);
                $vFim = strtotime($rv['dt_fim']) + $bufferLimpezaSeg;
                if ($vIni && $tsInicio < $vFim && $tsFim > $vIni) {
                    $ocupadasNoHorario[$nq] = true;
                }
            }
        }
    } catch (\Throwable $e) {}

    $livres = array_values(array_filter($candidatas, fn($nq) => empty($ocupadasNoHorario[$nq])));

    return [
        'disponivel' => !empty($livres),
        'qtd_disponiveis' => count($livres),
        'numero_quarto' => $livres[0] ?? null,
        'motivo' => empty($livres) ? 'Todas as suítes desta categoria já têm reserva neste horário.' : null
    ];
}

/**
 * Efetiva a reserva no ERP (`reservas` + `status` + MQTT quando chegada <= 2h).
 * Idempotente: não duplica se já foi efetivada pelo webhook ou pelo polling.
 */
function vitrineConfirmarReservaNoErp($conexao, $filial, $reservaId, $valorPagoReal = null) {
    require_once __DIR__ . '/mqtt_helper.php';

    $stmt = $conexao->prepare("SELECT * FROM vitrine_reservas WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $reservaId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if (!$row) return false;

    $valorPago = $valorPagoReal !== null ? (float)$valorPagoReal : (float)($row['valor_pix'] ?? 0);
    $jaEfetivada = !empty($row['erp_reserva_id']) && $row['status'] === 'ativa';
    if ($jaEfetivada) return true;

    $numQuarto = (int)$row['numero_quarto'];
    $dataEntrada = $row['data_entrada'] ?: date('Y-m-d');
    $horaEntrada = $row['horario_entrada'] ?: date('H:i:s');
    $periodo = $row['periodo'] ?: 'Período';
    $permTipo = (stripos($periodo, 'pernoite') !== false) ? 'pernoite' : 'periodo';
    $codigo = $row['codigo'];
    $nome = trim((string)($row['cliente_nome'] ?? ''));
    $tel = trim((string)($row['cliente_telefone'] ?? ''));
    $pixTag = $valorPago > 0 ? ' [PIX PAGO]' : '';
    $obsReserva = "ONLINE {$codigo}{$pixTag}" . ($nome ? " - {$nome}" : "") . " ({$tel}) • {$periodo}";

    $erpId = (int)($row['erp_reserva_id'] ?? 0);
    if ($erpId <= 0) {
        try {
            $stmtErp = $conexao->prepare("INSERT INTO reservas (numero_quarto, data_entrada, horario_entrada, tempo_permanencia, valor_pago, observacao) VALUES (?, ?, ?, ?, ?, ?)");
            if ($stmtErp) {
                $numStr = (string)$numQuarto;
                $valPagoStr = number_format($valorPago, 2, '.', '');
                $stmtErp->bind_param("ssssss", $numStr, $dataEntrada, $horaEntrada, $permTipo, $valPagoStr, $obsReserva);
                if ($stmtErp->execute()) {
                    $erpId = (int)$conexao->insert_id;
                }
                $stmtErp->close();
            }
        } catch (\Throwable $e) {}
    }

    $pixSt = ($row['pix_gateway'] && $row['pix_gateway'] !== 'nenhum') ? 'approved' : 'nao_exigido';
    $stmtUpd = $conexao->prepare("UPDATE vitrine_reservas SET status = 'ativa', pix_status = ?, erp_reserva_id = ?, pago_em = IF(? > 0, NOW(), pago_em) WHERE id = ?");
    $stmtUpd->bind_param("sidi", $pixSt, $erpId, $valorPago, $reservaId);
    $stmtUpd->execute();
    $stmtUpd->close();

    // Só marca imediatamente como azul (`reservado`) no painel se a chegada for em até 2 horas!
    $tsChegada = strtotime($dataEntrada . ' ' . $horaEntrada);
    if ($tsChegada && $tsChegada <= (time() + 2 * 3600)) {
        $stmtSt = $conexao->prepare("UPDATE status SET atualquarto = 'reservado', horastatus = NOW() WHERE numeroquarto = ? AND atualquarto = 'livre'");
        $stmtSt->bind_param("i", $numQuarto);
        $stmtSt->execute();
        $stmtSt->close();
        @publicarComandoMqtt($filial, json_encode(['id' => -1, 'comando' => "reservar {$numQuarto}"]));
    }

    return true;
}

// ==================== GATEWAYS PIX: MERCADO PAGO & TON/STONE ====================

function vitrineUrlWebhook($filial, $gateway, $secret) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'motelinteligente.com';
    return $scheme . '://' . $host . '/api/webhook_vitrine.php?filial=' . urlencode($filial)
        . '&gateway=' . urlencode($gateway)
        . '&secret=' . urlencode($secret);
}

function vitrineCriarCobrancaPix($cfg, $filial, $codigo, $valorPix, $descricao, $clienteNome) {
    $gw = $cfg['pix_gateway'] ?? 'nenhum';
    if ($valorPix <= 0 || $gw === 'nenhum') {
        return ['ok' => false, 'erro' => 'Gateway PIX não configurado.'];
    }

    $webhookUrl = vitrineUrlWebhook($filial, $gw, $cfg['webhook_secret'] ?? '');

    if ($gw === 'mercadopago') {
        $token = trim((string)($cfg['mp_access_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'erro' => 'Access Token do Mercado Pago não configurado no painel da Vitrine.'];
        }
        $expiraIso = date('Y-m-d\TH:i:s.000-03:00', time() + 15 * 60);
        $payload = [
            'transaction_amount' => round((float)$valorPix, 2),
            'payment_method_id' => 'pix',
            'description' => substr($descricao, 0, 120),
            'external_reference' => $codigo,
            'notification_url' => $webhookUrl,
            'date_of_expiration' => $expiraIso,
            'payer' => [
                'email' => 'reserva.' . strtolower($codigo) . '@motelinteligente.com',
                'first_name' => $clienteNome ?: 'Cliente'
            ]
        ];
        $ch = curl_init('https://api.mercadopago.com/v1/payments');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'X-Idempotency-Key: ' . $codigo . '-' . time()
            ]
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $json = json_decode((string)$resp, true);
        if ($httpCode >= 200 && $httpCode < 300 && !empty($json['id'])) {
            return [
                'ok' => true,
                'txid' => (string)$json['id'],
                'qr_code' => $json['point_of_interaction']['transaction_data']['qr_code'] ?? '',
                'qr_base64' => $json['point_of_interaction']['transaction_data']['qr_code_base64'] ?? ''
            ];
        }
        $errMsg = $json['message'] ?? ($curlErr ?: "HTTP $httpCode");
        return ['ok' => false, 'erro' => 'Mercado Pago recusou a cobrança PIX: ' . $errMsg];
    }

    if ($gw === 'ton_stone') {
        $provedor = $cfg['ton_provedor'] ?? 'pagarme_v5';
        $token = trim((string)($cfg['ton_api_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'erro' => 'Token da API Ton / Stone não configurado no painel da Vitrine.'];
        }

        if ($provedor === 'stone_openbank') {
            $accId = trim((string)($cfg['ton_account_id'] ?? ''));
            $chavePix = trim((string)($cfg['ton_chave_pix'] ?? ''));
            if ($chavePix === '') {
                return ['ok' => false, 'erro' => 'Informe a Chave PIX cadastrada na conta Stone / Ton.'];
            }
            $payload = [
                'calendario' => ['expiracao' => 900],
                'valor' => ['original' => number_format((float)$valorPix, 2, '.', '')],
                'chave' => $chavePix,
                'solicitacaoPagador' => substr($descricao . ' (' . $codigo . ')', 0, 140)
            ];
            $headers = [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'x-stone-idempotency-id: ' . $codigo . '-' . time()
            ];
            if ($accId !== '') $headers[] = 'x-stone-account-id: ' . $accId;

            $ch = curl_init('https://api.openbank.stone.com.br/api/v1/cob/');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => $headers
            ]);
            $resp = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $json = json_decode((string)$resp, true);
            $qr = $json['qr_code_copia_cola'] ?? ($json['pixCopiaECola'] ?? ($json['brcode'] ?? ''));
            $txid = $json['txid'] ?? ($json['id'] ?? '');
            if ($httpCode >= 200 && $httpCode < 300 && $txid !== '' && $qr !== '') {
                return ['ok' => true, 'txid' => (string)$txid, 'qr_code' => $qr, 'qr_base64' => ''];
            }
            return ['ok' => false, 'erro' => 'Stone OpenBank erro (HTTP ' . $httpCode . '): ' . ($json['message'] ?? $json['detail'] ?? 'verifique credenciais')];
        }

        // Padrão: Pagar.me / Stone API v5 (sk_...)
        $centavos = (int)round(((float)$valorPix) * 100);
        $payload = [
            'code' => $codigo,
            'items' => [[
                'amount' => $centavos,
                'description' => substr($descricao, 0, 120),
                'quantity' => 1,
                'code' => $codigo
            ]],
            'customer' => [
                'name' => $clienteNome ?: 'Cliente Reserva',
                'email' => 'reserva.' . strtolower($codigo) . '@motelinteligente.com',
                'type' => 'individual'
            ],
            'payments' => [[
                'payment_method' => 'pix',
                'pix' => [
                    'expires_in' => 900,
                    'additional_information' => [
                        ['name' => 'Reserva', 'value' => $codigo]
                    ]
                ]
            ]]
        ];
        $ch = curl_init('https://api.pagar.me/core/v5/orders');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($token . ':'),
                'Content-Type: application/json'
            ]
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $json = json_decode((string)$resp, true);
        $charge = $json['charges'][0] ?? null;
        $lastTx = $charge['last_transaction'] ?? [];
        $qr = $lastTx['qr_code'] ?? '';
        $txid = $json['id'] ?? ($charge['id'] ?? '');
        if ($httpCode >= 200 && $httpCode < 300 && $txid !== '' && $qr !== '') {
            return ['ok' => true, 'txid' => (string)$txid, 'qr_code' => $qr, 'qr_base64' => ''];
        }
        return ['ok' => false, 'erro' => 'Ton / Pagar.me erro (HTTP ' . $httpCode . '): ' . ($json['message'] ?? 'verifique sua chave secreta sk_...')];
    }

    return ['ok' => false, 'erro' => 'Gateway PIX desconhecido.'];
}

function vitrineConsultarStatusPixGateway($cfg, $gateway, $txid) {
    if (!$txid) return 'pending';

    if ($gateway === 'mercadopago') {
        $token = trim((string)($cfg['mp_access_token'] ?? ''));
        if ($token === '') return 'pending';
        $ch = curl_init('https://api.mercadopago.com/v1/payments/' . urlencode($txid));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $json = json_decode((string)$resp, true);
        $st = strtolower((string)($json['status'] ?? 'pending'));
        if ($st === 'approved') return 'approved';
        if (in_array($st, ['cancelled', 'rejected', 'refunded'], true)) return 'cancelled';
        return 'pending';
    }

    if ($gateway === 'ton_stone') {
        $token = trim((string)($cfg['ton_api_token'] ?? ''));
        if ($token === '') return 'pending';
        $provedor = $cfg['ton_provedor'] ?? 'pagarme_v5';

        if ($provedor === 'stone_openbank') {
            $headers = ['Authorization: Bearer ' . $token];
            if (!empty($cfg['ton_account_id'])) $headers[] = 'x-stone-account-id: ' . $cfg['ton_account_id'];
            $ch = curl_init('https://api.openbank.stone.com.br/api/v1/cob/' . urlencode($txid));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
            $resp = curl_exec($ch);
            curl_close($ch);
            $json = json_decode((string)$resp, true);
            $st = strtoupper((string)($json['status'] ?? ''));
            if ($st === 'CONCLUIDA' || $st === 'PAID') return 'approved';
            if (in_array($st, ['REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_PSP', 'CANCELLED'], true)) return 'cancelled';
            return 'pending';
        }

        // Pagar.me v5
        $ch = curl_init('https://api.pagar.me/core/v5/orders/' . urlencode($txid));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($token . ':')]
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $json = json_decode((string)$resp, true);
        $st = strtolower((string)($json['status'] ?? ''));
        if ($st === 'paid') return 'approved';
        if (in_array($st, ['canceled', 'failed'], true)) return 'cancelled';
        return 'pending';
    }

    return 'pending';
}
