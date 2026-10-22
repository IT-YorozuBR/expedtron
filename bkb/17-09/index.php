<?php
// Ponto de entrada da raiz do site. Expedicao.php já redireciona para
// login.php se o usuário não estiver autenticado (ver exigir_login()).
header('Location: Expedicao.php');
exit;
