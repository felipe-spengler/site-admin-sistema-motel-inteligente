<?php
date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../verificar_acesso.php';
require_once __DIR__ . '/../vitrine_helper.php';

if (!isset($_COOKIE['usuario_filial'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'erro' => 'Sessão expirada. Faça login novamente.']);
    exit;
}

$filial = strtolower(trim($_COOKIE['usuario_filial']));
$conexao = vitrineConectarFilial($filial);
if (!$conexao || $conexao->connect_error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro ao conectar ao banco da filial.']);
    exit;
}

verificarCookie($conexao, 'VitrineConfig.php');
verificarCargoUsuario(['admin']);
vitrineGarantirTabelas($conexao);

function carregarFotosCategoria($conexao, $tipoquarto) {
    $stmt = $conexao->prepare("SELECT fotos_json FROM vitrine_categorias WHERE LOWER(TRIM(tipoquarto)) = LOWER(TRIM(?)) LIMIT 1");
    $stmt->bind_param("s", $tipoquarto);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row && !empty($row['fotos_json'])) {
        $arr = json_decode($row['fotos_json'], true);
        if (is_array($arr)) return array_values(array_filter($arr));
    }
    return [];
}

function salvarFotosCategoria($conexao, $tipoquarto, $fotos) {
    $json = json_encode(array_values($fotos), JSON_UNESCAPED_SLASHES);
    $titulo = 'Suíte ' . ucfirst($tipoquarto);
    $stmt = $conexao->prepare("
        INSERT INTO vitrine_categorias (tipoquarto, titulo_exibicao, fotos_json)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE fotos_json = VALUES(fotos_json)
    ");
    $stmt->bind_param("sss", $tipoquarto, $titulo, $json);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function comprimirESalvarImagem($tmpPath, $ext, $destPath) {
    if (!function_exists('imagecreatetruecolor')) {
        return move_uploaded_file($tmpPath, $destPath);
    }

    $info = @getimagesize($tmpPath);
    if (!$info) return false;
    $w = (int)$info[0];
    $h = (int)$info[1];
    $mime = $info['mime'] ?? '';

    $img = null;
    if ($mime === 'image/jpeg' || $ext === 'jpg' || $ext === 'jpeg' || $ext === 'jfif') {
        $img = @imagecreatefromjpeg($tmpPath);
    } elseif ($mime === 'image/png' || $ext === 'png') {
        $img = @imagecreatefrompng($tmpPath);
    } elseif ($mime === 'image/webp' || $ext === 'webp') {
        if (function_exists('imagecreatefromwebp')) $img = @imagecreatefromwebp($tmpPath);
    }
    if (!$img) {
        return move_uploaded_file($tmpPath, $destPath);
    }

    // Corrige orientação EXIF de fotos tiradas no celular
    if (function_exists('exif_read_data') && ($mime === 'image/jpeg')) {
        $exif = @exif_read_data($tmpPath);
        $orient = (int)($exif['Orientation'] ?? 1);
        if ($orient === 3) $img = imagerotate($img, 180, 0);
        elseif ($orient === 6) $img = imagerotate($img, -90, 0);
        elseif ($orient === 8) $img = imagerotate($img, 90, 0);
        $w = imagesx($img);
        $h = imagesy($img);
    }

    $maxDim = 1400;
    if ($w > $maxDim || $h > $maxDim) {
        $ratio = $maxDim / max($w, $h);
        $nw = max(1, (int)round($w * $ratio));
        $nh = max(1, (int)round($h * $ratio));
        $dst = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        $img = $dst;
    }

    $ok = imagejpeg($img, $destPath, 82);
    imagedestroy($img);
    return $ok;
}

// Ações JSON (excluir foto, definir capa, adicionar URL)
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $acao = $body['acao'] ?? '';
    $tipo = trim((string)($body['tipoquarto'] ?? ''));
    if ($tipo === '') {
        echo json_encode(['ok' => false, 'erro' => 'Categoria não informada.']);
        $conexao->close();
        exit;
    }

    $fotos = carregarFotosCategoria($conexao, $tipo);

    if ($acao === 'excluir_foto') {
        $url = trim((string)($body['url'] ?? ''));
        $fotos = array_values(array_filter($fotos, fn($f) => $f !== $url));
        salvarFotosCategoria($conexao, $tipo, $fotos);
        // Remove arquivo local se estiver dentro de imagens/vitrine/<filial>/
        $prefixSeguro = "imagens/vitrine/{$filial}/";
        if (strpos($url, $prefixSeguro) === 0 && strpos($url, '..') === false) {
            $abs = realpath(__DIR__ . '/../' . $url);
            $baseAbs = realpath(__DIR__ . '/../imagens/vitrine');
            if ($abs && $baseAbs && strpos($abs, $baseAbs) === 0 && is_file($abs)) {
                @unlink($abs);
            }
        }
        echo json_encode(['ok' => true, 'fotos' => $fotos]);
        $conexao->close();
        exit;
    }

    if ($acao === 'definir_capa') {
        $url = trim((string)($body['url'] ?? ''));
        $outras = array_values(array_filter($fotos, fn($f) => $f !== $url));
        array_unshift($outras, $url);
        salvarFotosCategoria($conexao, $tipo, $outras);
        echo json_encode(['ok' => true, 'fotos' => $outras]);
        $conexao->close();
        exit;
    }

    if ($acao === 'adicionar_url') {
        $url = trim((string)($body['url'] ?? ''));
        if (!preg_match('/^https?:\/\//i', $url)) {
            echo json_encode(['ok' => false, 'erro' => 'Informe uma URL válida (http:// ou https://).']);
            $conexao->close();
            exit;
        }
        if (!in_array($url, $fotos, true)) {
            $fotos[] = $url;
            salvarFotosCategoria($conexao, $tipo, $fotos);
        }
        echo json_encode(['ok' => true, 'fotos' => $fotos]);
        $conexao->close();
        exit;
    }

    echo json_encode(['ok' => false, 'erro' => 'Ação inválida.']);
    $conexao->close();
    exit;
}

// Upload multi-arquivo (multipart/form-data)
$tipo = trim((string)($_POST['tipoquarto'] ?? ''));
if ($tipo === '' || empty($_FILES['fotos'])) {
    echo json_encode(['ok' => false, 'erro' => 'Selecione ao menos uma imagem.']);
    $conexao->close();
    exit;
}

$slugFilial = preg_replace('/[^a-z0-9_-]/', '', $filial);
$slugCat = preg_replace('/[^a-z0-9_-]/', '_', strtolower($tipo));
$dirRel = "imagens/vitrine/{$slugFilial}";
$dirAbs = __DIR__ . '/../' . $dirRel;

if (!is_dir($dirAbs) && !@mkdir($dirAbs, 0775, true)) {
    echo json_encode(['ok' => false, 'erro' => "Não foi possível criar a pasta {$dirRel} no servidor."]);
    $conexao->close();
    exit;
}

$fotos = carregarFotosCategoria($conexao, $tipo);
$allowed = ['jpg', 'jpeg', 'png', 'webp', 'jfif'];
$files = $_FILES['fotos'];
$count = is_array($files['name']) ? count($files['name']) : 1;
$salvas = 0;

for ($i = 0; $i < $count; $i++) {
    $err = is_array($files['error']) ? $files['error'][$i] : $files['error'];
    if ($err !== UPLOAD_ERR_OK) continue;
    $origName = is_array($files['name']) ? $files['name'][$i] : $files['name'];
    $tmpPath = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) continue;

    $fileName = $slugCat . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.jpg';
    $destAbs = $dirAbs . '/' . $fileName;
    if (comprimirESalvarImagem($tmpPath, $ext, $destAbs)) {
        $fotos[] = $dirRel . '/' . $fileName;
        $salvas++;
    }
}

if ($salvas === 0) {
    echo json_encode(['ok' => false, 'erro' => 'Nenhuma imagem válida foi enviada (use JPG, PNG ou WebP).']);
    $conexao->close();
    exit;
}

salvarFotosCategoria($conexao, $tipo, $fotos);
$conexao->close();

echo json_encode(['ok' => true, 'salvas' => $salvas, 'fotos' => $fotos], JSON_UNESCAPED_UNICODE);
