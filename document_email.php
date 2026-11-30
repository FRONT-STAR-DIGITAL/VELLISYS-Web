<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$id = (int) ($_GET['id'] ?? post('id'));
$doc = $id > 0 ? load_document($id) : null;
flash('Email sharing is paused on the desk. Use WhatsApp or Print instead.', 'err');
if ($doc) {
    redirect('document_view.php?id=' . (int) $doc['id']);
}
redirect('dashboard.php');
