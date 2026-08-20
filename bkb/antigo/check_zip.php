<?php
echo class_exists('ZipArchive') ? '✅ ZipArchive HABILITADO' : '❌ ZipArchive NÃO habilitado';
echo '<br>Versão PHP: ' . phpversion();