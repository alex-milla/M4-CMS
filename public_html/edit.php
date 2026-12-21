<?php
// Compatibilidad: la edición de publicaciones vive ahora en el panel
// (entrada/edit-post.php), con el menú de administración visible.
// Esta página solo redirige, conservando el id de la publicación.
include_once 'config.php';
include_once 'db/functions.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$target = adminUrl('edit-post.php');
if ($id > 0) $target .= '?id=' . $id;

header('Location: ' . $target);
exit;
