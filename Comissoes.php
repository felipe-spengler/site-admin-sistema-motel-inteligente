<?php
date_default_timezone_set('America/Sao_Paulo');

if (!isset($_COOKIE['usuario_cargo']) || !isset($_COOKIE['usuario_filial'])) {
    header("Location: index.php");
    exit();
}

$cargo = strtolower(trim($_COOKIE['usuario_cargo']));
$filial = $_COOKIE['usuario_filial'];
$nomeCookie = trim($_COOKIE['usuario_nome'] ?? '');
$loginCookie = strtolower(trim($_COOKIE['usuario_login'] ?? ''));

switch ($filial) {
    case "abelardo": include 'conexaoAbelardo.php'; break;
    case "toledo": include 'conexao2.php'; break;
    case "xanxere": include 'conexaoXanxere.php'; break;
    case "venus": include 'conexaoVenus.php'; break;
    default: die("Filial inválida.");
}

$conexao = conectarAoBanco();
include 'verificar_acesso.php';

$paginaAtual = basename($_SERVER['PHP_SELF']);
verificarCookie($conexao, $paginaAtual);
verificarCargoUsuario(['admin', 'gerente', 'comum']);

if ($conexao === null) {
    die("Erro na conexão com o banco de dados.");
}

// ==================== 1. AUTO-MIGRAÇÃO SEGURA ====================
function comissoesColunaExiste(mysqli $conn, string $tabela, string $coluna): bool {
    $t = $conn->real_escape_string($tabela);
    $c = $conn->real_escape_string($coluna);
    $res = @$conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return ($res && $res->num_rows > 0);
}

function comissoesGarantirEstrutura(mysqli $conn): void {
    // Garante colunas de rastreio em registralocado, registravendido e prevendidos sem gerar erro de coluna duplicada
    $alteracoes = [
        ['registralocado', 'usuario_inicio', 'VARCHAR(100) DEFAULT NULL'],
        ['registravendido', 'usuario_venda', 'VARCHAR(100) DEFAULT NULL'],
        ['prevendidos', 'usuario_venda', 'VARCHAR(100) DEFAULT NULL'],
        ['registralocado', 'pacote_status', 'VARCHAR(20) DEFAULT NULL'],
        ['registralocado', 'pacote_valor_fixo', 'DECIMAL(10,2) DEFAULT NULL'],
        ['registralocado', 'pacote_diarias', 'INT DEFAULT 1'],
        ['registralocado', 'pacote_motivo', 'VARCHAR(255) DEFAULT NULL'],
        ['registralocado', 'pacote_solicitado_por', 'VARCHAR(100) DEFAULT NULL'],
        ['registralocado', 'pacote_aprovado_por', 'VARCHAR(100) DEFAULT NULL'],
        ['registralocado', 'pacote_aprovado_em', 'TIMESTAMP NULL DEFAULT NULL'],
        ['registralocado', 'pacote_limite_saida', 'DATETIME DEFAULT NULL'],
    ];
    foreach ($alteracoes as [$tab, $col, $def]) {
        if (!comissoesColunaExiste($conn, $tab, $col)) {
            @$conn->query("ALTER TABLE `{$tab}` ADD COLUMN `{$col}` {$def}");
        }
    }

    // Tabela de configuração de metas e comissões
    @$conn->query("
        CREATE TABLE IF NOT EXISTS metas_comissao_config (
            id INT NOT NULL PRIMARY KEY,
            ativo TINYINT(1) NOT NULL DEFAULT 0,
            valores_categorias_json TEXT NOT NULL,
            valor_prato_cozinha DECIMAL(10,2) NOT NULL DEFAULT 4.00,
            valor_minimo_prato DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            franquia_minima_locacoes INT NOT NULL DEFAULT 0,
            gerente_login VARCHAR(100) DEFAULT NULL,
            gerente_meta_minima INT NOT NULL DEFAULT 260,
            gerente_degrau_locacoes INT NOT NULL DEFAULT 10,
            gerente_valor_degrau DECIMAL(10,2) NOT NULL DEFAULT 50.00,
            ignorar_usuarios VARCHAR(255) NOT NULL DEFAULT 'admin',
            atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            atualizado_por VARCHAR(100) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    if (!comissoesColunaExiste($conn, 'metas_comissao_config', 'ativo')) {
        @$conn->query("ALTER TABLE metas_comissao_config ADD COLUMN ativo TINYINT(1) NOT NULL DEFAULT 1 AFTER id");
    }
}

function comissoesValorPadraoCategoria(string $cat): float {
    $low = mb_strtolower(trim($cat), 'UTF-8');
    if (str_contains($low, 'master')) return 7.00;
    if (str_contains($low, 'hidro') || str_contains($low, '50') || str_contains($low, 'temat') || str_contains($low, 'temát')) return 3.00;
    return 1.00;
}

comissoesGarantirEstrutura($conexao);

// ==================== 2. CATEGORIAS DE QUARTO & FUNCIONÁRIOS ====================
$categoriasQuarto = [];
$resCats = @$conexao->query("SELECT COALESCE(NULLIF(TRIM(tipoquarto), ''), 'Padrão') AS tipo, MIN(valorquarto) AS v FROM quartos GROUP BY tipo ORDER BY v ASC, tipo ASC");
if ($resCats) {
    while ($rc = $resCats->fetch_assoc()) {
        $categoriasQuarto[] = $rc['tipo'];
    }
}
if (empty($categoriasQuarto)) {
    $categoriasQuarto = ['Luxo', 'Hidro', '50 tons', 'Master'];
}

// Mapa de funcionários (login -> nome / cargo)
$mapaFuncionarios = []; // login_lower => ['login' => ..., 'nome' => ..., 'cargo' => ...]
$loginGerentePadrao = '';
$resFuncs = @$conexao->query("SELECT loginfuncionario, nomefuncionario, cargofuncionario FROM funcionario ORDER BY nomefuncionario ASC");
if ($resFuncs) {
    while ($rf = $resFuncs->fetch_assoc()) {
        $lg = strtolower(trim((string)($rf['loginfuncionario'] ?? '')));
        if ($lg === '') continue;
        $nm = trim((string)($rf['nomefuncionario'] ?? $lg));
        $cg = strtolower(trim((string)($rf['cargofuncionario'] ?? 'comum')));
        $mapaFuncionarios[$lg] = ['login' => $lg, 'nome' => $nm, 'cargo' => $cg];
        if ($cg === 'gerente' && $loginGerentePadrao === '') {
            $loginGerentePadrao = $lg;
        }
    }
}
if ($loginGerentePadrao === '' && isset($mapaFuncionarios['wender'])) {
    $loginGerentePadrao = 'wender';
}

// Descobrir login real do usuário logado (mesmo se ainda não tinha cookie usuario_login)
$meuLogin = $loginCookie;
if ($meuLogin === '' && $nomeCookie !== '') {
    $nomeLow = mb_strtolower($nomeCookie, 'UTF-8');
    foreach ($mapaFuncionarios as $lg => $info) {
        if (mb_strtolower($info['nome'], 'UTF-8') === $nomeLow || $lg === $nomeLow) {
            $meuLogin = $lg;
            break;
        }
    }
    if ($meuLogin === '') {
        $meuLogin = strtolower(explode(' ', $nomeCookie)[0]);
    }
}
$meuNomeExibir = $mapaFuncionarios[$meuLogin]['nome'] ?? ($nomeCookie !== '' ? $nomeCookie : $meuLogin);

// ==================== 3. CARREGAR / SALVAR CONFIGURAÇÃO ====================
function carregarConfigComissao(mysqli $conn, array $categoriasQuarto, string $gerentePadrao, string $filial): array {
    $padraoCats = [];
    foreach ($categoriasQuarto as $c) {
        $padraoCats[$c] = comissoesValorPadraoCategoria($c);
    }

    $res = @$conn->query("SELECT * FROM metas_comissao_config WHERE id = 1 LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $catsSalvas = json_decode((string)$row['valores_categorias_json'], true);
        if (!is_array($catsSalvas)) $catsSalvas = [];
        $catsFinal = [];
        foreach ($categoriasQuarto as $c) {
            if (array_key_exists($c, $catsSalvas)) {
                $catsFinal[$c] = (float)$catsSalvas[$c];
            } else {
                // Busca case-insensitive
                $achou = null;
                foreach ($catsSalvas as $k => $v) {
                    if (mb_strtolower(trim($k), 'UTF-8') === mb_strtolower(trim($c), 'UTF-8')) {
                        $achou = (float)$v;
                        break;
                    }
                }
                $catsFinal[$c] = ($achou !== null) ? $achou : comissoesValorPadraoCategoria($c);
            }
        }
        return [
            'ativo' => isset($row['ativo']) ? (int)$row['ativo'] : ($filial === 'venus' ? 1 : 0),
            'valores_categorias' => $catsFinal,
            'valor_prato_cozinha' => (float)$row['valor_prato_cozinha'],
            'valor_minimo_prato' => (float)$row['valor_minimo_prato'],
            'franquia_minima_locacoes' => (int)$row['franquia_minima_locacoes'],
            'gerente_login' => strtolower(trim((string)($row['gerente_login'] ?? ''))),
            'gerente_meta_minima' => (int)$row['gerente_meta_minima'],
            'gerente_degrau_locacoes' => max(1, (int)$row['gerente_degrau_locacoes']),
            'gerente_valor_degrau' => (float)$row['gerente_valor_degrau'],
            'ignorar_usuarios' => trim((string)($row['ignorar_usuarios'] ?? 'admin')),
            'atualizado_em' => $row['atualizado_em'] ?? null,
            'atualizado_por' => $row['atualizado_por'] ?? null,
        ];
    }

    // Insere configuração padrão automaticamente (ativo por padrão só no Vênus; outros motéis ativam no painel Admin)
    $ativoPadrao = ($filial === 'venus') ? 1 : 0;
    $jsonPadrao = json_encode($padraoCats, JSON_UNESCAPED_UNICODE);
    $stmt = @$conn->prepare("
        INSERT INTO metas_comissao_config
            (id, ativo, valores_categorias_json, valor_prato_cozinha, valor_minimo_prato, franquia_minima_locacoes,
             gerente_login, gerente_meta_minima, gerente_degrau_locacoes, gerente_valor_degrau, ignorar_usuarios, atualizado_por)
        VALUES (1, ?, ?, 4.00, 0.00, 0, ?, 260, 10, 50.00, 'admin', 'sistema')
    ");
    if ($stmt) {
        $stmt->bind_param("iss", $ativoPadrao, $jsonPadrao, $gerentePadrao);
        @$stmt->execute();
        $stmt->close();
    }

    return [
        'ativo' => $ativoPadrao,
        'valores_categorias' => $padraoCats,
        'valor_prato_cozinha' => 4.00,
        'valor_minimo_prato' => 0.00,
        'franquia_minima_locacoes' => 0,
        'gerente_login' => $gerentePadrao,
        'gerente_meta_minima' => 260,
        'gerente_degrau_locacoes' => 10,
        'gerente_valor_degrau' => 50.00,
        'ignorar_usuarios' => 'admin',
        'atualizado_em' => null,
        'atualizado_por' => 'sistema',
    ];
}

$mensagemFeedback = '';
$tipoFeedback = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'salvar_config' && $cargo === 'admin') {
    $ativoPost = isset($_POST['ativo']) && $_POST['ativo'] == '1' ? 1 : 0;
    $catsPost = $_POST['cat_valor'] ?? [];
    $novasCats = [];
    foreach ($categoriasQuarto as $c) {
        $raw = isset($catsPost[$c]) ? str_replace(',', '.', trim((string)$catsPost[$c])) : '0';
        $novasCats[$c] = max(0, round((float)$raw, 2));
    }
    $valorPrato = max(0, round((float)str_replace(',', '.', (string)($_POST['valor_prato_cozinha'] ?? '4')), 2));
    $valorMinPrato = max(0, round((float)str_replace(',', '.', (string)($_POST['valor_minimo_prato'] ?? '0')), 2));
    $franquiaMin = max(0, (int)($_POST['franquia_minima_locacoes'] ?? 0));
    $gerLogin = strtolower(trim((string)($_POST['gerente_login'] ?? '')));
    $gerMeta = max(0, (int)($_POST['gerente_meta_minima'] ?? 260));
    $gerDegrau = max(1, (int)($_POST['gerente_degrau_locacoes'] ?? 10));
    $gerValorDegrau = max(0, round((float)str_replace(',', '.', (string)($_POST['gerente_valor_degrau'] ?? '50')), 2));
    $ignorar = trim((string)($_POST['ignorar_usuarios'] ?? 'admin'));
    $jsonCats = json_encode($novasCats, JSON_UNESCAPED_UNICODE);

    $stmt = $conexao->prepare("
        INSERT INTO metas_comissao_config
            (id, ativo, valores_categorias_json, valor_prato_cozinha, valor_minimo_prato, franquia_minima_locacoes,
             gerente_login, gerente_meta_minima, gerente_degrau_locacoes, gerente_valor_degrau, ignorar_usuarios, atualizado_por)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            ativo = VALUES(ativo),
            valores_categorias_json = VALUES(valores_categorias_json),
            valor_prato_cozinha = VALUES(valor_prato_cozinha),
            valor_minimo_prato = VALUES(valor_minimo_prato),
            franquia_minima_locacoes = VALUES(franquia_minima_locacoes),
            gerente_login = VALUES(gerente_login),
            gerente_meta_minima = VALUES(gerente_meta_minima),
            gerente_degrau_locacoes = VALUES(gerente_degrau_locacoes),
            gerente_valor_degrau = VALUES(gerente_valor_degrau),
            ignorar_usuarios = VALUES(ignorar_usuarios),
            atualizado_por = VALUES(atualizado_por)
    ");
    if ($stmt) {
        $stmt->bind_param("isddisiidss", $ativoPost, $jsonCats, $valorPrato, $valorMinPrato, $franquiaMin, $gerLogin, $gerMeta, $gerDegrau, $gerValorDegrau, $ignorar, $meuLogin);
        if ($stmt->execute()) {
            $mensagemFeedback = 'Regras de metas e comissões salvas com sucesso!';
        } else {
            $mensagemFeedback = 'Erro ao salvar configuração: ' . $stmt->error;
            $tipoFeedback = 'danger';
        }
        $stmt->close();
    }
}

$cfg = carregarConfigComissao($conexao, $categoriasQuarto, $loginGerentePadrao, $filial);

// Se programa estiver desativado e usuário comum tentar acessar direto pela URL, volta para quartos.php
if ($cargo === 'comum' && empty($cfg['ativo'])) {
    $mi_metas_ativo = !empty($cfg['ativo']);
$conexao->close();
    header("Location: quartos.php");
    exit();
}

// ==================== 4. MESES COM DADOS ====================
$mesesDisponiveis = [];
$resMeses = @$conexao->query("
    SELECT DISTINCT DATE_FORMAT(c.horaabre, '%Y-%m') AS ym
    FROM caixa c
    WHERE c.horaabre IS NOT NULL
    ORDER BY ym DESC
");
if ($resMeses) {
    while ($rm = $resMeses->fetch_assoc()) {
        if (!empty($rm['ym'])) $mesesDisponiveis[] = $rm['ym'];
    }
}
$mesAtualYm = date('Y-m');
if (!in_array($mesAtualYm, $mesesDisponiveis, true)) {
    array_unshift($mesesDisponiveis, $mesAtualYm);
}

$mesSelecionado = isset($_GET['mes']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mes'])
    ? $_GET['mes']
    : ($mesesDisponiveis[0] ?? $mesAtualYm);

$nomesMesesPt = [
    '01'=>'Janeiro','02'=>'Fevereiro','03'=>'Março','04'=>'Abril',
    '05'=>'Maio','06'=>'Junho','07'=>'Julho','08'=>'Agosto',
    '09'=>'Setembro','10'=>'Outubro','11'=>'Novembro','12'=>'Dezembro'
];
function formatarMesLabel(string $ym, array $nomes): string {
    [$y, $m] = explode('-', $ym);
    return ($nomes[$m] ?? $m) . '/' . $y;
}

$inicioMes = $mesSelecionado . '-01 00:00:00';
$fimMes = date('Y-m-d 23:59:59', strtotime($mesSelecionado . '-01 +1 month -1 day'));

// ==================== 5. CONSULTAR LOCAÇÕES & PRATOS DO MÊS ====================
// Turnos abertos no mês por usuário
$turnosPorUsuario = [];
$stmtT = $conexao->prepare("
    SELECT LOWER(TRIM(usuarioabre)) AS usr, COUNT(*) AS turnos
    FROM caixa
    WHERE horaabre BETWEEN ? AND ?
    GROUP BY usr
");
if ($stmtT) {
    $stmtT->bind_param("ss", $inicioMes, $fimMes);
    $stmtT->execute();
    $resT = $stmtT->get_result();
    while ($rt = $resT->fetch_assoc()) {
        if (!empty($rt['usr'])) $turnosPorUsuario[$rt['usr']] = (int)$rt['turnos'];
    }
    $stmtT->close();
}

// Locações do mês (agrupadas pelo mês de abertura do caixa, igual EvolucaoVendas.php)
// Usa usuario_inicio gravado pelo Java; para histórico antigo sem usuario_inicio, faz fallback pelo turno ativo no horainicio
$temUsuarioInicio = comissoesColunaExiste($conexao, 'registralocado', 'usuario_inicio');
$exprUsuarioLoc = $temUsuarioInicio
    ? "LOWER(TRIM(COALESCE(
            NULLIF(TRIM(l.usuario_inicio), ''),
            (SELECT c2.usuarioabre FROM caixa c2
             WHERE l.horainicio >= c2.horaabre
               AND (c2.horafecha IS NULL OR l.horainicio <= c2.horafecha)
             ORDER BY c2.horaabre DESC LIMIT 1),
            c.usuarioabre,
            'sem_usuario'
       )))"
    : "LOWER(TRIM(COALESCE(
            (SELECT c2.usuarioabre FROM caixa c2
             WHERE l.horainicio >= c2.horaabre
               AND (c2.horafecha IS NULL OR l.horainicio <= c2.horafecha)
             ORDER BY c2.horaabre DESC LIMIT 1),
            c.usuarioabre,
            'sem_usuario'
       )))";

// Limite de desconto configurado no sistema (até esse % mantém bônus; acima perde — exceto Pacote Fixo aprovado)
$limiteDescontoSistema = 0;
$resLimD = @$conexao->query("SELECT limitadesconto FROM configuracoes LIMIT 1");
if ($resLimD && $rowLimD = $resLimD->fetch_assoc()) {
    $limiteDescontoSistema = max(0, (int)($rowLimD['limitadesconto'] ?? 0));
}

$totalLocacoesMes = 0;
$dadosPorUsuario = [];

$garantirUsr = function(string $usr) use (&$dadosPorUsuario, &$turnosPorUsuario, $categoriasQuarto) {
    if (!isset($dadosPorUsuario[$usr])) {
        $catsZero = [];
        foreach ($categoriasQuarto as $c) $catsZero[$c] = 0;
        $dadosPorUsuario[$usr] = [
            'login' => $usr,
            'turnos' => $turnosPorUsuario[$usr] ?? 0,
            'cats' => $catsZero,
            'total_loc' => 0,
            'sem_bonus_desconto' => 0,
            'pratos' => 0,
            'fat_pratos' => 0.0,
        ];
    }
};

$temPacoteStatus = comissoesColunaExiste($conexao, 'registralocado', 'pacote_status');
$exprPacote = $temPacoteStatus ? "COALESCE(l.pacote_status, '')" : "''";

$sqlLocs = "
    SELECT
        {$exprUsuarioLoc} AS usr,
        COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipo,
        COALESCE(l.valorquarto, 0) AS vq,
        COALESCE(l.valorconsumo, 0) AS vc,
        COALESCE(l.pagodinheiro, 0) + COALESCE(l.pagopix, 0) + COALESCE(l.pagocartao, 0) AS vpago,
        {$exprPacote} AS pstatus
    FROM registralocado l
    INNER JOIN caixa c ON c.id = l.idcaixaatual
    LEFT JOIN quartos q ON q.numeroquarto = l.numquarto
    WHERE c.horaabre BETWEEN ? AND ?
";
$stmtL = $conexao->prepare($sqlLocs);
if ($stmtL) {
    $stmtL->bind_param("ss", $inicioMes, $fimMes);
    $stmtL->execute();
    $resL = $stmtL->get_result();
    while ($rl = $resL->fetch_assoc()) {
        $usr = $rl['usr'] ?: 'sem_usuario';
        $tipo = $rl['tipo'] ?: 'Padrão';
        $totalLocacoesMes++;
        if (!in_array($tipo, $categoriasQuarto, true)) {
            $categoriasQuarto[] = $tipo;
            if (!isset($cfg['valores_categorias'][$tipo])) {
                $cfg['valores_categorias'][$tipo] = comissoesValorPadraoCategoria($tipo);
            }
        }
        $garantirUsr($usr);

        $ehPacoteAprovado = (strtoupper(trim((string)$rl['pstatus'])) === 'APROVADO');
        $bruto = (float)$rl['vq'] + (float)$rl['vc'];
        $pago = (float)$rl['vpago'];
        $descPct = ($bruto > 0 && $pago > 0 && $pago < $bruto) ? (($bruto - $pago) / $bruto) * 100.0 : 0.0;
        $estourouDesconto = ($limiteDescontoSistema > 0 && !$ehPacoteAprovado && $descPct > ($limiteDescontoSistema + 0.5));

        if ($estourouDesconto) {
            $dadosPorUsuario[$usr]['sem_bonus_desconto']++;
        } else {
            $dadosPorUsuario[$usr]['cats'][$tipo] = ($dadosPorUsuario[$usr]['cats'][$tipo] ?? 0) + 1;
            $dadosPorUsuario[$usr]['total_loc']++;
        }
    }
    $stmtL->close();
}

// Pratos da Cozinha vendidos no mês
$temUsuarioVenda = comissoesColunaExiste($conexao, 'registravendido', 'usuario_venda');
$exprUsuarioVenda = $temUsuarioVenda
    ? "LOWER(TRIM(COALESCE(NULLIF(TRIM(r.usuario_venda), ''), c.usuarioabre, 'sem_usuario')))"
    : "LOWER(TRIM(COALESCE(c.usuarioabre, 'sem_usuario')))";

$sqlPratos = "
    SELECT
        {$exprUsuarioVenda} AS usr,
        SUM(r.quantidade) AS qtd_pratos,
        ROUND(SUM(r.valortotal), 2) AS fat_pratos
    FROM registravendido r
    INNER JOIN produtos p ON p.idproduto = r.idproduto
    INNER JOIN caixa c ON c.id = r.idcaixaatual
    WHERE c.horaabre BETWEEN ? AND ?
      AND UPPER(COALESCE(p.categoria, '')) = 'COZINHA'
      AND r.valorunidade >= ?
    GROUP BY usr
";
$stmtP = $conexao->prepare($sqlPratos);
if ($stmtP) {
    $minP = (float)$cfg['valor_minimo_prato'];
    $stmtP->bind_param("ssd", $inicioMes, $fimMes, $minP);
    $stmtP->execute();
    $resP = $stmtP->get_result();
    while ($rp = $resP->fetch_assoc()) {
        $usr = $rp['usr'] ?: 'sem_usuario';
        $garantirUsr($usr);
        $dadosPorUsuario[$usr]['pratos'] += (int)$rp['qtd_pratos'];
        $dadosPorUsuario[$usr]['fat_pratos'] += (float)$rp['fat_pratos'];
    }
    $stmtP->close();
}

// Garante que o próprio usuário logado apareça (mesmo se ainda tiver 0 vendas no mês!)
if ($cargo !== 'admin' && $meuLogin !== '') {
    $garantirUsr($meuLogin);
}

// ==================== 6. CÁLCULO DOS BÔNUS ====================
$usuariosIgnorados = array_filter(array_map(
    fn($s) => strtolower(trim($s)),
    explode(',', $cfg['ignorar_usuarios'])
));

// Ordenar categorias por menor valor (para aplicar franquia mínima nas mais baratas primeiro, caso configurada)
$catsOrdenadasPorValor = $categoriasQuarto;
usort($catsOrdenadasPorValor, fn($a, $b) => ($cfg['valores_categorias'][$a] ?? 0) <=> ($cfg['valores_categorias'][$b] ?? 0));

// Cálculo do Extra de Volume do Gerente
$gerenteExcedente = max(0, $totalLocacoesMes - $cfg['gerente_meta_minima']);
$gerenteDegrausAtingidos = ($cfg['gerente_degrau_locacoes'] > 0)
    ? (int)floor($gerenteExcedente / $cfg['gerente_degrau_locacoes'])
    : 0;
$gerenteBonusVolume = round($gerenteDegrausAtingidos * $cfg['gerente_valor_degrau'], 2);
$proxDegrauLocacoes = $cfg['gerente_meta_minima'] + (($gerenteDegrausAtingidos + 1) * $cfg['gerente_degrau_locacoes']);
$faltamProximoDegrau = max(0, $proxDegrauLocacoes - $totalLocacoesMes);

$totalPagarEquipe = 0.0;
$totalReferenciaAdmin = 0.0;
$totalPratosMes = 0;

$listaCalculada = [];
foreach ($dadosPorUsuario as $usr => $d) {
    $ehIgnorado = in_array($usr, $usuariosIgnorados, true);
    $ehGerenteMeta = ($cfg['gerente_login'] !== '' && $usr === $cfg['gerente_login']);

    // Aplica franquia mínima opcional (desconta primeiro das suítes mais baratas)
    $franquiaRest = max(0, (int)$cfg['franquia_minima_locacoes']);
    $bonusSuites = 0.0;
    $detalheCats = [];
    foreach ($catsOrdenadasPorValor as $cat) {
        $qtd = (int)($d['cats'][$cat] ?? 0);
        $descontar = min($qtd, $franquiaRest);
        $franquiaRest -= $descontar;
        $qtdPaga = $qtd - $descontar;
        $valUnit = (float)($cfg['valores_categorias'][$cat] ?? 0);
        $sub = round($qtdPaga * $valUnit, 2);
        $bonusSuites += $sub;
        $detalheCats[$cat] = [
            'qtd' => $qtd,
            'qtd_paga' => $qtdPaga,
            'unit' => $valUnit,
            'subtotal' => $sub
        ];
    }

    $bonusPratos = round($d['pratos'] * (float)$cfg['valor_prato_cozinha'], 2);
    $bonusVol = $ehGerenteMeta ? $gerenteBonusVolume : 0.0;
    $bonusTotal = round($bonusSuites + $bonusPratos + $bonusVol, 2);

    $totalPratosMes += $d['pratos'];
    if ($ehIgnorado) {
        $totalReferenciaAdmin += $bonusTotal;
    } else {
        $totalPagarEquipe += $bonusTotal;
    }

    $nomeExib = $mapaFuncionarios[$usr]['nome'] ?? ucfirst($usr);
    $cargoUsr = $mapaFuncionarios[$usr]['cargo'] ?? ($ehIgnorado ? 'admin' : 'comum');

    $listaCalculada[$usr] = [
        'login' => $usr,
        'nome' => $nomeExib,
        'cargo' => $cargoUsr,
        'ignorado' => $ehIgnorado,
        'eh_gerente_meta' => $ehGerenteMeta,
        'turnos' => $d['turnos'],
        'total_loc' => $d['total_loc'],
        'sem_bonus_desconto' => $d['sem_bonus_desconto'] ?? 0,
        'cats' => $detalheCats,
        'pratos' => $d['pratos'],
        'bonus_suites' => $bonusSuites,
        'bonus_pratos' => $bonusPratos,
        'bonus_volume' => $bonusVol,
        'bonus_total' => $bonusTotal,
    ];
}

// Ordena: equipe primeiro (maior bônus no topo), ignorados/admin por último
uasort($listaCalculada, function($a, $b) {
    if ($a['ignorado'] !== $b['ignorado']) return $a['ignorado'] ? 1 : -1;
    return $b['bonus_total'] <=> $a['bonus_total'];
});

// ==================== 7. ÚLTIMAS LOCAÇÕES & PRATOS DO PRÓPRIO USUÁRIO (PARA COMUM/GERENTE) ====================
$ultimosLancamentos = [];
if ($cargo !== 'admin' && $meuLogin !== '') {
    $sqlUlt = "
        SELECT l.idlocacao, l.numquarto,
               COALESCE(NULLIF(TRIM(q.tipoquarto), ''), 'Padrão') AS tipo,
               l.horainicio
        FROM registralocado l
        INNER JOIN caixa c ON c.id = l.idcaixaatual
        LEFT JOIN quartos q ON q.numeroquarto = l.numquarto
        WHERE c.horaabre BETWEEN ? AND ?
          AND {$exprUsuarioLoc} = ?
        ORDER BY l.horainicio DESC
        LIMIT 25
    ";
    $stmtU = $conexao->prepare($sqlUlt);
    if ($stmtU) {
        $stmtU->bind_param("sss", $inicioMes, $fimMes, $meuLogin);
        $stmtU->execute();
        $resU = $stmtU->get_result();
        while ($ru = $resU->fetch_assoc()) {
            $ultimosLancamentos[] = $ru;
        }
        $stmtU->close();
    }
}

// Lista de logins candidatos para o select de Gerente
$todosLoginsConhecidos = array_unique(array_merge(
    array_keys($mapaFuncionarios),
    array_keys($dadosPorUsuario)
));
sort($todosLoginsConhecidos);

$mi_metas_ativo = !empty($cfg['ativo']);
$conexao->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $cargo === 'comum' ? 'Minhas Metas & Bônus' : 'Metas & Comissões' ?> - Motel Inteligente</title>
    <link rel="icon" href="imagens/iconeMI.png" type="image/png" sizes="32x32">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: #f4f7fb;
            color: #0f172a;
        }
        .main-container { max-width: 1240px; margin: 0 auto; }
        .page-hero {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 60%, #1d4ed8 140%);
            color: #fff;
            border-radius: 18px;
            padding: 20px 24px;
            box-shadow: 0 14px 32px -12px rgba(15, 23, 42, 0.42);
        }
        .kpi-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: 0 6px 20px -12px rgba(15, 23, 42, 0.1);
            height: 100%;
        }
        .kpi-label {
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
        }
        .kpi-val {
            font-size: 1.65rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
        }
        .section-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 8px 24px -14px rgba(15, 23, 42, 0.12);
            overflow: hidden;
        }
        .section-header {
            padding: 14px 20px;
            border-bottom: 1px solid #e2e8f0;
            background: #f8fafc;
        }
        .rule-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 999px;
            padding: 5px 12px;
            font-size: 0.8rem;
            font-weight: 700;
        }
        .rule-pill.amber {
            background: #fffbeb;
            border-color: #fde68a;
            color: #92400e;
        }
        .rule-pill.green {
            background: #ecfdf5;
            border-color: #a7f3d0;
            color: #065f46;
        }
        .bonus-big-card {
            background: linear-gradient(135deg, #059669 0%, #10b981 100%);
            color: #fff;
            border-radius: 18px;
            padding: 22px 24px;
            box-shadow: 0 14px 30px -10px rgba(5, 150, 105, 0.45);
        }
        .cat-mini-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 14px 16px;
            transition: transform 0.12s ease;
        }
        .cat-mini-card:hover { transform: translateY(-2px); }
        .table thead th {
            font-size: 0.74rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #64748b;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        .table td { vertical-align: middle; font-size: 0.88rem; }
        .row-ref { background: #f8fafc; color: #64748b; }
        .sim-banner {
            background: linear-gradient(90deg, #eff6ff 0%, #ecfdf5 100%);
            border: 1px solid #93c5fd;
            border-radius: 12px;
            padding: 12px 16px;
        }
    </style>
</head>
<body>

<div class="container-fluid py-3 px-3 px-md-4 main-container">

    <!-- HERO -->
    <div class="page-hero mb-3">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-trophy-fill fs-4 text-warning"></i>
                    <h4 class="mb-0 fw-bold">
                        <?= $cargo === 'comum' ? 'Minhas Metas & Bônus' : 'Metas & Comissões da Equipe' ?>
                    </h4>
                    <span class="badge bg-light text-dark text-uppercase ms-1"><?= htmlspecialchars($filial) ?></span>
                </div>
                <div class="small text-white-50">
                    <?php if ($cargo === 'admin'): ?>
                        Acompanhamento individual por suíte, cozinha e meta de volume do gerente
                    <?php else: ?>
                        Olá, <strong class="text-white"><?= htmlspecialchars($meuNomeExibir) ?></strong> • Acompanhe seu progresso em tempo real
                    <?php endif; ?>
                </div>
            </div>

            <form method="GET" class="d-flex align-items-center gap-2">
                <label class="small text-white-50 fw-semibold mb-0">Mês:</label>
                <select name="mes" class="form-select form-select-sm fw-bold" style="min-width: 170px; border-radius: 10px;" onchange="this.form.submit()">
                    <?php foreach ($mesesDisponiveis as $ym): ?>
                        <option value="<?= htmlspecialchars($ym) ?>" <?= $ym === $mesSelecionado ? 'selected' : '' ?>>
                            <?= htmlspecialchars(formatarMesLabel($ym, $nomesMesesPt)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <?php if ($mensagemFeedback !== ''): ?>
        <div class="alert alert-<?= $tipoFeedback ?> alert-dismissible fade show rounded-3 shadow-sm mb-3" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($mensagemFeedback) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- REGRAS ATIVAS (VISÍVEL PARA TODOS) -->
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <span class="small fw-bold text-muted me-1"><i class="bi bi-stars text-warning"></i> Regras ativas:</span>
        <?php foreach ($categoriasQuarto as $cat): ?>
            <span class="rule-pill">
                <?= htmlspecialchars($cat) ?>: R$ <?= number_format((float)($cfg['valores_categorias'][$cat] ?? 0), 2, ',', '.') ?>
            </span>
        <?php endforeach; ?>
        <span class="rule-pill amber">
            <i class="bi bi-egg-fried"></i> Prato Cozinha: R$ <?= number_format($cfg['valor_prato_cozinha'], 2, ',', '.') ?>
        </span>
        <?php if ($cfg['franquia_minima_locacoes'] > 0): ?>
            <span class="rule-pill" style="background:#f1f5f9;border-color:#cbd5e1;color:#334155;">
                Franquia: <?= (int)$cfg['franquia_minima_locacoes'] ?> loc.
            </span>
        <?php endif; ?>
        <?php if ($limiteDescontoSistema > 0): ?>
            <span class="rule-pill" style="background:#fef2f2;border-color:#fecaca;color:#991b1b;">
                <i class="bi bi-percent"></i> Desc. &gt; <?= $limiteDescontoSistema ?>% não pontua (exceto Pacote Fixo)
            </span>
        <?php endif; ?>
        <?php if ($cargo !== 'comum' && $cfg['gerente_login'] !== ''): ?>
            <span class="rule-pill green">
                <i class="bi bi-graph-up-arrow"></i> Extra Gerente: +R$ <?= number_format($cfg['gerente_valor_degrau'], 2, ',', '.') ?> a cada <?= (int)$cfg['gerente_degrau_locacoes'] ?> loc. acima de <?= (int)$cfg['gerente_meta_minima'] ?>
            </span>
        <?php endif; ?>
    </div>

    <?php if ($cargo !== 'admin'): ?>
        <!-- ==================== VISÃO USUÁRIO COMUM / GERENTE ==================== -->
        <?php
            $meu = $listaCalculada[$meuLogin] ?? [
                'login' => $meuLogin, 'nome' => $meuNomeExibir, 'turnos' => 0, 'total_loc' => 0,
                'cats' => [], 'pratos' => 0, 'bonus_suites' => 0, 'bonus_pratos' => 0,
                'bonus_volume' => 0, 'bonus_total' => 0, 'eh_gerente_meta' => false
            ];
        ?>

        <!-- Card Principal de Saldo Acumulado -->
        <div class="bonus-big-card mb-3">
            <div class="row align-items-center g-3">
                <div class="col-md-7">
                    <div class="small text-uppercase fw-bold opacity-75">
                        Seu bônus acumulado em <?= htmlspecialchars(formatarMesLabel($mesSelecionado, $nomesMesesPt)) ?>
                    </div>
                    <div style="font-size: 2.5rem; font-weight: 800; line-height: 1.1;" class="my-1">
                        R$ <?= number_format($meu['bonus_total'], 2, ',', '.') ?>
                    </div>
                    <div class="small opacity-90">
                        Suítes: <strong>R$ <?= number_format($meu['bonus_suites'], 2, ',', '.') ?></strong>
                        • Cozinha: <strong>R$ <?= number_format($meu['bonus_pratos'], 2, ',', '.') ?></strong>
                        <?php if ($meu['eh_gerente_meta']): ?>
                            • Volume Gerente: <strong>R$ <?= number_format($meu['bonus_volume'], 2, ',', '.') ?></strong>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-5 text-md-end">
                    <div class="d-inline-flex gap-3 bg-white bg-opacity-10 rounded-3 px-3 py-2">
                        <div class="text-center">
                            <div class="small opacity-75">Locações</div>
                            <div class="fs-4 fw-bold"><?= (int)$meu['total_loc'] ?></div>
                        </div>
                        <div class="vr bg-white opacity-25"></div>
                        <div class="text-center">
                            <div class="small opacity-75">Pratos</div>
                            <div class="fs-4 fw-bold"><?= (int)$meu['pratos'] ?></div>
                        </div>
                        <div class="vr bg-white opacity-25"></div>
                        <div class="text-center">
                            <div class="small opacity-75">Turnos</div>
                            <div class="fs-4 fw-bold"><?= (int)$meu['turnos'] ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Barra de Meta de Volume (se for o Gerente configurado) -->
        <?php if ($meu['eh_gerente_meta']): ?>
            <?php
                $metaBase = max(1, (int)$cfg['gerente_meta_minima']);
                $pctMeta = min(100, round(($totalLocacoesMes / $metaBase) * 100));
            ?>
            <div class="section-card mb-3 p-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="fw-bold">
                        <i class="bi bi-speedometer2 text-primary me-1"></i>
                        Meta de Volume da Casa (Gerente)
                    </div>
                    <span class="badge bg-success fs-6">
                        +R$ <?= number_format($gerenteBonusVolume, 2, ',', '.') ?> (<?= $gerenteDegrausAtingidos ?> degrau<?= $gerenteDegrausAtingidos === 1 ? '' : 's' ?>)
                    </span>
                </div>
                <div class="progress mb-2" style="height: 14px; border-radius: 999px;">
                    <div class="progress-bar <?= $totalLocacoesMes >= $cfg['gerente_meta_minima'] ? 'bg-success' : 'bg-primary' ?>"
                         style="width: <?= $pctMeta ?>%;"></div>
                </div>
                <div class="d-flex flex-wrap justify-content-between small text-muted">
                    <span>Total do motel no mês: <strong class="text-dark"><?= $totalLocacoesMes ?> locações</strong> (mínimo: <?= (int)$cfg['gerente_meta_minima'] ?>)</span>
                    <span>
                        <?php if ($totalLocacoesMes < $cfg['gerente_meta_minima']): ?>
                            Faltam <strong class="text-primary"><?= $cfg['gerente_meta_minima'] - $totalLocacoesMes ?></strong> locações para atingir o mínimo
                        <?php else: ?>
                            Faltam <strong class="text-success"><?= $faltamProximoDegrau ?></strong> locações para o próximo degrau (<?= $proxDegrauLocacoes ?> loc. = +R$ <?= number_format($cfg['gerente_valor_degrau'], 2, ',', '.') ?>)
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        <?php endif; ?>

        <!-- Detalhamento por Categoria de Suíte + Cozinha -->
        <div class="row g-3 mb-3">
            <?php foreach ($categoriasQuarto as $cat): ?>
                <?php
                    $infoC = $meu['cats'][$cat] ?? ['qtd'=>0, 'qtd_paga'=>0, 'unit'=>(float)($cfg['valores_categorias'][$cat] ?? 0), 'subtotal'=>0];
                ?>
                <div class="col-6 col-md-3">
                    <div class="cat-mini-card h-100">
                        <div class="small fw-bold text-muted text-uppercase"><?= htmlspecialchars($cat) ?></div>
                        <div class="d-flex align-items-baseline justify-content-between mt-1">
                            <span class="fs-3 fw-bold text-dark"><?= (int)$infoC['qtd'] ?></span>
                            <span class="fw-bold text-success">R$ <?= number_format($infoC['subtotal'], 2, ',', '.') ?></span>
                        </div>
                        <div class="small text-muted mt-1">
                            R$ <?= number_format($infoC['unit'], 2, ',', '.') ?> / locação
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="col-6 col-md-3">
                <div class="cat-mini-card h-100" style="border-color:#fde68a;background:#fffdf5;">
                    <div class="small fw-bold text-warning-emphasis text-uppercase"><i class="bi bi-egg-fried me-1"></i>Pratos Cozinha</div>
                    <div class="d-flex align-items-baseline justify-content-between mt-1">
                        <span class="fs-3 fw-bold text-dark"><?= (int)$meu['pratos'] ?></span>
                        <span class="fw-bold text-success">R$ <?= number_format($meu['bonus_pratos'], 2, ',', '.') ?></span>
                    </div>
                    <div class="small text-muted mt-1">
                        R$ <?= number_format($cfg['valor_prato_cozinha'], 2, ',', '.') ?> / prato
                    </div>
                </div>
            </div>
        </div>

        <!-- Extrato Resumido do Bônus (linha por linha: tipo -> quantidade x valor = subtotal -> total) -->
        <div class="section-card mb-3">
            <div class="section-header d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="bi bi-receipt-cutoff text-success me-1"></i> Extrato Detalhado do Seu Bônus</span>
                <span class="small text-muted"><?= htmlspecialchars(formatarMesLabel($mesSelecionado, $nomesMesesPt)) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Origem</th>
                            <th class="text-center">Quantidade</th>
                            <th class="text-end">Valor Unitário</th>
                            <th class="text-end">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categoriasQuarto as $cat): ?>
                            <?php $infoC = $meu['cats'][$cat] ?? ['qtd'=>0, 'qtd_paga'=>0, 'unit'=>(float)($cfg['valores_categorias'][$cat] ?? 0), 'subtotal'=>0]; ?>
                            <tr>
                                <td class="fw-semibold">Locações na <?= htmlspecialchars($cat) ?></td>
                                <td class="text-center fw-bold"><?= (int)$infoC['qtd'] ?> locaç<?= (int)$infoC['qtd'] === 1 ? 'ão' : 'ões' ?></td>
                                <td class="text-end text-muted">R$ <?= number_format($infoC['unit'], 2, ',', '.') ?></td>
                                <td class="text-end fw-bold text-success">R$ <?= number_format($infoC['subtotal'], 2, ',', '.') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr>
                            <td class="fw-semibold"><i class="bi bi-egg-fried text-warning me-1"></i>Pratos da Cozinha</td>
                            <td class="text-center fw-bold"><?= (int)$meu['pratos'] ?> prato<?= (int)$meu['pratos'] === 1 ? '' : 's' ?></td>
                            <td class="text-end text-muted">R$ <?= number_format($cfg['valor_prato_cozinha'], 2, ',', '.') ?></td>
                            <td class="text-end fw-bold text-success">R$ <?= number_format($meu['bonus_pratos'], 2, ',', '.') ?></td>
                        </tr>
                        <?php if ($meu['eh_gerente_meta']): ?>
                            <tr>
                                <td class="fw-semibold"><i class="bi bi-graph-up-arrow text-primary me-1"></i>Extra Volume Gerente (<?= (int)$totalLocacoesMes ?> loc.)</td>
                                <td class="text-center fw-bold"><?= $gerenteDegrausAtingidos ?> degrau<?= $gerenteDegrausAtingidos === 1 ? '' : 's' ?></td>
                                <td class="text-end text-muted">R$ <?= number_format($cfg['gerente_valor_degrau'], 2, ',', '.') ?></td>
                                <td class="text-end fw-bold text-primary">R$ <?= number_format($meu['bonus_volume'], 2, ',', '.') ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="table-light">
                            <th colspan="3" class="text-end text-uppercase small">Total Acumulado no Mês</th>
                            <th class="text-end fs-5 text-success">R$ <?= number_format($meu['bonus_total'], 2, ',', '.') ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <!-- Últimas locações contabilizadas para você -->
        <div class="section-card">
            <div class="section-header d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="bi bi-clock-history text-primary me-1"></i> Últimas Locações Contabilizadas</span>
                <span class="small text-muted">Até 25 mais recentes do mês</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Data / Hora</th>
                            <th>Suíte</th>
                            <th>Categoria</th>
                            <th class="text-end">Comissão</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ultimosLancamentos)): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">Nenhuma locação registrada para você neste mês ainda.</td></tr>
                        <?php else: ?>
                            <?php foreach ($ultimosLancamentos as $ul): ?>
                                <?php $vUnit = (float)($cfg['valores_categorias'][$ul['tipo']] ?? 0); ?>
                                <tr>
                                    <td><?= !empty($ul['horainicio']) ? date('d/m H:i', strtotime($ul['horainicio'])) : '—' ?></td>
                                    <td class="fw-bold">Suíte <?= (int)$ul['numquarto'] ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($ul['tipo']) ?></span></td>
                                    <td class="text-end fw-bold text-success">+ R$ <?= number_format($vUnit, 2, ',', '.') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php else: ?>
        <!-- ==================== VISÃO ADMIN (EQUIPE + CONFIGURADOR + SIMULADOR) ==================== -->
        <div class="row g-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="kpi-card">
                    <div class="kpi-label">Total a Pagar (Equipe)</div>
                    <div class="kpi-val text-success mt-1" id="kpiTotalEquipe">R$ <?= number_format($totalPagarEquipe, 2, ',', '.') ?></div>
                    <div class="small text-muted mt-1">Exclui usuários de referência</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card">
                    <div class="kpi-label">Locações no Mês</div>
                    <div class="kpi-val mt-1"><?= (int)$totalLocacoesMes ?></div>
                    <div class="small text-muted mt-1"><?= (int)$totalPratosMes ?> pratos de cozinha</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card">
                    <div class="kpi-label">Extra Gerente (<?= htmlspecialchars($cfg['gerente_login'] ?: '—') ?>)</div>
                    <div class="kpi-val text-primary mt-1" id="kpiExtraGerente">R$ <?= number_format($gerenteBonusVolume, 2, ',', '.') ?></div>
                    <div class="small text-muted mt-1" id="kpiExtraGerenteDesc">
                        Meta mín: <?= (int)$cfg['gerente_meta_minima'] ?> • <?= $gerenteDegrausAtingidos ?> degrau(s)
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="kpi-card">
                    <div class="kpi-label">Referência Admin (Economizado)</div>
                    <div class="kpi-val text-secondary mt-1" id="kpiRefAdmin">R$ <?= number_format($totalReferenciaAdmin, 2, ',', '.') ?></div>
                    <div class="small text-muted mt-1">Gerado nos turnos admin</div>
                </div>
            </div>
        </div>

        <!-- Tabela Consolidada por Funcionário -->
        <div class="section-card mb-4">
            <div class="section-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <span class="fw-bold"><i class="bi bi-people-fill text-primary me-1"></i> Fechamento por Funcionário — <?= htmlspecialchars(formatarMesLabel($mesSelecionado, $nomesMesesPt)) ?></span>
                </div>
                <button class="btn btn-sm btn-outline-primary fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#painelConfigMetas">
                    <i class="bi bi-sliders me-1"></i> Configurar Regras &amp; Simular
                </button>
            </div>
            <div class="table-responsive">
                <table class="table table-hover mb-0" id="tabelaEquipe">
                    <thead>
                        <tr>
                            <th>Funcionário</th>
                            <th class="text-center">Turnos</th>
                            <?php foreach ($categoriasQuarto as $cat): ?>
                                <th class="text-center"><?= htmlspecialchars($cat) ?></th>
                            <?php endforeach; ?>
                            <th class="text-center">Pratos</th>
                            <th class="text-end">Vendas (R$)</th>
                            <th class="text-end">Vol. Gerente</th>
                            <th class="text-end">Total Bônus</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($listaCalculada)): ?>
                            <tr><td colspan="<?= count($categoriasQuarto) + 6 ?>" class="text-center text-muted py-4">Sem locações registradas neste mês.</td></tr>
                        <?php else: ?>
                            <?php foreach ($listaCalculada as $u): ?>
                                <tr class="<?= $u['ignorado'] ? 'row-ref' : '' ?>" data-login="<?= htmlspecialchars($u['login']) ?>">
                                    <td>
                                        <div class="fw-bold">
                                            <?= htmlspecialchars($u['nome']) ?>
                                            <?php if ($u['eh_gerente_meta']): ?>
                                                <span class="badge bg-primary-subtle text-primary ms-1">Gerente</span>
                                            <?php endif; ?>
                                            <?php if ($u['ignorado']): ?>
                                                <span class="badge bg-secondary-subtle text-secondary ms-1">Referência</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="small text-muted">
                                            @<?= htmlspecialchars($u['login']) ?> • <?= (int)$u['total_loc'] ?> loc.
                                            <?php if (!empty($u['sem_bonus_desconto'])): ?>
                                                <span class="text-danger">• <?= (int)$u['sem_bonus_desconto'] ?> desc.&gt;<?= $limiteDescontoSistema ?>%</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-center"><?= (int)$u['turnos'] ?></td>
                                    <?php foreach ($categoriasQuarto as $cat): ?>
                                        <td class="text-center fw-semibold"><?= (int)($u['cats'][$cat]['qtd'] ?? 0) ?></td>
                                    <?php endforeach; ?>
                                    <td class="text-center fw-semibold"><?= (int)$u['pratos'] ?></td>
                                    <td class="text-end cell-vendas">R$ <?= number_format($u['bonus_suites'] + $u['bonus_pratos'], 2, ',', '.') ?></td>
                                    <td class="text-end cell-volume">
                                        <?= $u['bonus_volume'] > 0 ? 'R$ ' . number_format($u['bonus_volume'], 2, ',', '.') : '—' ?>
                                    </td>
                                    <td class="text-end fw-bold fs-6 cell-total <?= $u['ignorado'] ? 'text-secondary' : 'text-success' ?>">
                                        R$ <?= number_format($u['bonus_total'], 2, ',', '.') ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Painel Configurável + Simulador ao Vivo -->
        <div class="collapse show" id="painelConfigMetas">
            <div class="section-card">
                <div class="section-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-bold"><i class="bi bi-sliders text-primary me-1"></i> Configurar Regras de Metas &amp; Simulador em Tempo Real</span>
                        <div class="small text-muted">Altere qualquer número abaixo para simular na hora o resultado deste mês — só grava quando clicar em Salvar.</div>
                    </div>
                    <?php if (!empty($cfg['atualizado_em'])): ?>
                        <span class="small text-muted">Última edição: <?= date('d/m/Y H:i', strtotime($cfg['atualizado_em'])) ?> (<?= htmlspecialchars($cfg['atualizado_por'] ?? '') ?>)</span>
                    <?php endif; ?>
                </div>

                <form method="POST" class="p-3 p-md-4" id="formConfigMetas">
                    <input type="hidden" name="acao" value="salvar_config">

                    <!-- Chave Ativar/Desativar para funcionários comuns -->
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3 mb-4 rounded-3 border" style="background: <?= !empty($cfg['ativo']) ? '#ecfdf5' : '#f8fafc' ?>; border-color: <?= !empty($cfg['ativo']) ? '#a7f3d0' : '#cbd5e1' ?> !important;">
                        <div>
                            <div class="fw-bold">
                                <i class="bi bi-toggle-<?= !empty($cfg['ativo']) ? 'on text-success' : 'off text-secondary' ?> me-1"></i>
                                Exibir aba "Minhas Metas" para funcionários comuns
                            </div>
                            <div class="small text-muted">
                                Quando desativado, apenas o Admin vê esta tela (ótimo para testar ou para motéis que não usam bônus).
                            </div>
                        </div>
                        <div class="form-check form-switch fs-5 mb-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="inAtivo" name="ativo" value="1" <?= !empty($cfg['ativo']) ? 'checked' : '' ?>>
                            <label class="form-check-label small fw-bold" for="inAtivo"><?= !empty($cfg['ativo']) ? 'Ativado' : 'Desativado' ?></label>
                        </div>
                    </div>

                    <!-- Preview ao vivo do simulador -->
                    <div class="sim-banner mb-4 flex-wrap justify-content-between align-items-center gap-2 d-none" id="simBanner">
                        <div>
                            <span class="badge bg-primary me-1">SIMULAÇÃO AO VIVO</span>
                            <span class="small fw-semibold">Total da equipe com os novos valores: <strong class="text-success fs-6" id="simTotalEquipe">—</strong></span>
                            <span class="small text-muted ms-2" id="simDiff">—</span>
                        </div>
                        <button type="submit" class="btn btn-sm btn-success fw-bold">
                            <i class="bi bi-check-lg me-1"></i> Aplicar e Salvar
                        </button>
                    </div>

                    <h6 class="fw-bold text-uppercase small text-muted mb-2">1) Comissão por Categoria de Suíte (R$ por locação iniciada)</h6>
                    <div class="row g-3 mb-4">
                        <?php foreach ($categoriasQuarto as $cat): ?>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-bold mb-1"><?= htmlspecialchars($cat) ?> (R$)</label>
                                <input type="number" step="0.50" min="0"
                                       class="form-control sim-input sim-cat"
                                       name="cat_valor[<?= htmlspecialchars($cat) ?>]"
                                       data-cat="<?= htmlspecialchars($cat) ?>"
                                       value="<?= number_format((float)($cfg['valores_categorias'][$cat] ?? 0), 2, '.', '') ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <h6 class="fw-bold text-uppercase small text-muted mb-2">2) Cozinha &amp; Franquia</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-6 col-md-4">
                            <label class="form-label small fw-bold mb-1">Prato da Cozinha (R$ / un.)</label>
                            <input type="number" step="0.50" min="0" class="form-control sim-input"
                                   id="inValorPrato" name="valor_prato_cozinha"
                                   value="<?= number_format($cfg['valor_prato_cozinha'], 2, '.', '') ?>">
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small fw-bold mb-1">Preço mín. do prato (R$)</label>
                            <input type="number" step="1" min="0" class="form-control"
                                   name="valor_minimo_prato"
                                   value="<?= number_format($cfg['valor_minimo_prato'], 2, '.', '') ?>">
                            <div class="form-text">0 = conta todos os itens de Cozinha</div>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-bold mb-1">Franquia mínima (loc./pessoa)</label>
                            <input type="number" step="1" min="0" class="form-control sim-input"
                                   id="inFranquia" name="franquia_minima_locacoes"
                                   value="<?= (int)$cfg['franquia_minima_locacoes'] ?>">
                            <div class="form-text">0 = ganha desde a 1ª locação</div>
                        </div>
                    </div>

                    <h6 class="fw-bold text-uppercase small text-muted mb-2">3) Meta de Volume do Gerente</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-bold mb-1">Login do Gerente</label>
                            <select class="form-select sim-input" id="inGerLogin" name="gerente_login">
                                <option value="">(Nenhum)</option>
                                <?php foreach ($todosLoginsConhecidos as $lg): ?>
                                    <option value="<?= htmlspecialchars($lg) ?>" <?= $lg === $cfg['gerente_login'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars(($mapaFuncionarios[$lg]['nome'] ?? ucfirst($lg)) . " (@{$lg})") ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-bold mb-1">Mínimo de Locações</label>
                            <input type="number" step="5" min="0" class="form-control sim-input"
                                   id="inGerMeta" name="gerente_meta_minima"
                                   value="<?= (int)$cfg['gerente_meta_minima'] ?>">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-bold mb-1">A cada X locações</label>
                            <input type="number" step="1" min="1" class="form-control sim-input"
                                   id="inGerDegrau" name="gerente_degrau_locacoes"
                                   value="<?= (int)$cfg['gerente_degrau_locacoes'] ?>">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-bold mb-1">Bônus por degrau (R$)</label>
                            <input type="number" step="5" min="0" class="form-control sim-input"
                                   id="inGerValor" name="gerente_valor_degrau"
                                   value="<?= number_format($cfg['gerente_valor_degrau'], 2, '.', '') ?>">
                        </div>
                    </div>

                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold mb-1">Logins de referência (não entram no total a pagar)</label>
                            <input type="text" class="form-control sim-input" id="inIgnorar" name="ignorar_usuarios"
                                   value="<?= htmlspecialchars($cfg['ignorar_usuarios']) ?>" placeholder="Ex: admin, felipe">
                            <div class="form-text">Separados por vírgula</div>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <button type="submit" class="btn btn-primary fw-bold px-4 py-2 rounded-3 shadow-sm">
                                <i class="bi bi-save me-1"></i> Salvar Regras de Comissão
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

</div>

<?php include 'menu.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($cargo === 'admin'): ?>
<script>
// Simulador ao vivo para o Admin brincar com os números antes de salvar!
const DADOS_MES = <?= json_encode(array_values($listaCalculada), JSON_UNESCAPED_UNICODE) ?>;
const TOTAL_LOCS_MES = <?= (int)$totalLocacoesMes ?>;
const TOTAL_SALVO_EQUIPE = <?= json_encode(round($totalPagarEquipe, 2)) ?>;

function fmtBRL(v) {
    return 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function recalcularSimulacao() {
    const valCats = {};
    document.querySelectorAll('.sim-cat').forEach(inp => {
        valCats[inp.dataset.cat] = Math.max(0, parseFloat(inp.value) || 0);
    });
    const valPrato = Math.max(0, parseFloat(document.getElementById('inValorPrato').value) || 0);
    const franquia = Math.max(0, parseInt(document.getElementById('inFranquia').value, 10) || 0);
    const gerLogin = (document.getElementById('inGerLogin').value || '').trim().toLowerCase();
    const gerMeta = Math.max(0, parseInt(document.getElementById('inGerMeta').value, 10) || 0);
    const gerDegrau = Math.max(1, parseInt(document.getElementById('inGerDegrau').value, 10) || 1);
    const gerVal = Math.max(0, parseFloat(document.getElementById('inGerValor').value) || 0);
    const ignorar = (document.getElementById('inIgnorar').value || '')
        .split(',').map(s => s.trim().toLowerCase()).filter(Boolean);

    const degraus = Math.floor(Math.max(0, TOTAL_LOCS_MES - gerMeta) / gerDegrau);
    const bonusVolGer = degraus * gerVal;

    const catsOrd = Object.keys(valCats).sort((a, b) => valCats[a] - valCats[b]);

    let totEquipe = 0;
    let totAdmin = 0;

    DADOS_MES.forEach(u => {
        let franq = franquia;
        let bSuites = 0;
        catsOrd.forEach(cat => {
            const qtd = (u.cats && u.cats[cat]) ? (u.cats[cat].qtd || 0) : 0;
            const desc = Math.min(qtd, franq);
            franq -= desc;
            bSuites += (qtd - desc) * (valCats[cat] || 0);
        });
        const bPratos = (u.pratos || 0) * valPrato;
        const bVol = (gerLogin !== '' && u.login === gerLogin) ? bonusVolGer : 0;
        const bTot = bSuites + bPratos + bVol;

        const ehIgn = ignorar.includes(u.login);
        if (ehIgn) totAdmin += bTot; else totEquipe += bTot;

        const tr = document.querySelector(`#tabelaEquipe tr[data-login="${CSS.escape(u.login)}"]`);
        if (tr) {
            tr.querySelector('.cell-vendas').textContent = fmtBRL(bSuites + bPratos);
            tr.querySelector('.cell-volume').textContent = bVol > 0 ? fmtBRL(bVol) : '—';
            tr.querySelector('.cell-total').textContent = fmtBRL(bTot);
        }
    });

    document.getElementById('kpiTotalEquipe').textContent = fmtBRL(totEquipe);
    document.getElementById('kpiExtraGerente').textContent = fmtBRL(bonusVolGer);
    document.getElementById('kpiExtraGerenteDesc').textContent = `Meta mín: ${gerMeta} • ${degraus} degrau(s)`;
    document.getElementById('kpiRefAdmin').textContent = fmtBRL(totAdmin);

    const diff = totEquipe - TOTAL_SALVO_EQUIPE;
    const banner = document.getElementById('simBanner');
    banner.classList.remove('d-none');
    banner.classList.add('d-flex');
    document.getElementById('simTotalEquipe').textContent = fmtBRL(totEquipe);
    const diffEl = document.getElementById('simDiff');
    if (Math.abs(diff) < 0.01) {
        diffEl.textContent = '(igual ao salvo)';
    } else if (diff > 0) {
        diffEl.innerHTML = `<span class="text-danger fw-bold">(+${fmtBRL(diff)} vs salvo)</span>`;
    } else {
        diffEl.innerHTML = `<span class="text-success fw-bold">(-${fmtBRL(Math.abs(diff))} vs salvo)</span>`;
    }
}

document.querySelectorAll('.sim-input').forEach(el => {
    el.addEventListener('input', recalcularSimulacao);
    el.addEventListener('change', recalcularSimulacao);
});
</script>
<?php endif; ?>
</body>
</html>
