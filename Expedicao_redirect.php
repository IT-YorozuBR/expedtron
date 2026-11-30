<?php
// Redirecionamento para o novo endereço do sistema.
// Uso: no servidor antigo, renomear este arquivo para Expedicao.php
// (substitui o original; guarde o antigo como Expedicao.php.bak).
//
// 307 (e não 301/302): mantém o método e o corpo da requisição, então um
// POST de coletor/bipagem chega ao destino como POST. Também não fica em
// cache no navegador, permitindo trocar o destino depois.
$destino = 'http://exped.sistemas.yab.local/Expedicao.php';

$query = $_SERVER['QUERY_STRING'] ?? '';
if ($query !== '') {
    $destino .= '?' . $query;
}

http_response_code(307);
header('Location: ' . $destino);
exit;
