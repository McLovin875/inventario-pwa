<?php
require_once __DIR__ . '/config/database.php';

try {
    $pdo = getPgInventarioConnection();
    
    $query = "
        SELECT 
            b.cve_bien,
            b.nombre as bien_nombre,
            b.cve_articulo,
            art.nombre as articulo_nombre,
            art.cve_familia,
            fam.nombre as familia_nombre,
            fam.cve_tipo
        FROM bienes b
        LEFT JOIN articulos art ON b.cve_articulo = art.cve_articulo
        LEFT JOIN familias_articulos fam ON art.cve_familia = fam.cve_familia
        WHERE b.cve_bien = 35
    ";
    
    $stmt = $pdo->query($query);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $articulos = [];
    if ($result) {
        $stmt2 = $pdo->prepare("SELECT cve_articulo, nombre, cve_familia FROM articulos WHERE cve_familia = :cve_familia");
        $stmt2->execute([':cve_familia' => $result['cve_familia']]);
        $articulos = $stmt2->fetchAll(PDO::FETCH_ASSOC);
    }
    
    echo "<h1>Resultado de la consulta</h1>";
    echo "<pre>";
    print_r([
        'bien' => $result,
        'articulos_en_familia' => $articulos
    ]);
    echo "</pre>";
    exit;
    
} catch (Exception $e) {
    echo "<h1>Error</h1>";
    echo "<pre>" . $e->getMessage() . "</pre>";
}
