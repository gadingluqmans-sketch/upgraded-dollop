<?php
/**
 * Checkout API
 * Handles transaction processing with automatic stock updates
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

// PASTIKAN JALUR INI BENAR! Sesuaikan jika database.php tidak berada di '../config/database.php'
require_once '../config/database.php';

// Hanya izinkan POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Only POST method is allowed']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

// Get POST data
$data = json_decode(file_get_contents("php://input"));

// Validasi data input
if (empty($data->items) || !isset($data->total)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid data: items and total are required']);
    exit;
}

try {
    // 1. Start transaction
    $db->beginTransaction();

    // 2. Insert into penjualan table
    $queryPenjualan = "INSERT INTO penjualan (TanggalPenjualan, TotalHarga, PelangganID) 
                       VALUES (NOW(), :total, :pelangganId)";
    
    $stmtPenjualan = $db->prepare($queryPenjualan);
    
    // Gunakan NULL jika PelangganID tidak disertakan (untuk non-member)
    $pelangganId = isset($data->pelangganId) && $data->pelangganId !== '' ? $data->pelangganId : null;

    $stmtPenjualan->bindParam(':total', $data->total);
    $stmtPenjualan->bindParam(':pelangganId', $pelangganId);
    
    if (!$stmtPenjualan->execute()) {
        throw new Exception('Failed to insert sale record');
    }
    
    // Dapatkan ID Penjualan yang baru saja dibuat
    $penjualanId = $db->lastInsertId();

    // 3. Insert into detailpenjualan and update stock
    $queryDetail = "INSERT INTO detailpenjualan (PenjualanID, ProdukID, JumlahProduk, Subtotal) 
                    VALUES (:penjualanId, :produkId, :jumlah, :subtotal)";
    
    // Kueri kritis untuk mengurangi stok DAN mengecek stok yang cukup
    $queryStock = "UPDATE produk SET Stok = Stok - :jumlah WHERE ProdukID = :produkId AND Stok >= :jumlah_cek"; 
    
    $stmtDetail = $db->prepare($queryDetail);
    $stmtStock = $db->prepare($queryStock);

    foreach ($data->items as $item) {
        // Cek data item
        if (empty($item->ProdukID) || !isset($item->quantity) || !isset($item->subtotal)) {
            throw new Exception('Invalid item data detected.');
        }

        // a. Insert detail penjualan
        $stmtDetail->bindParam(':penjualanId', $penjualanId);
        $stmtDetail->bindParam(':produkId', $item->ProdukID);
        $stmtDetail->bindParam(':jumlah', $item->quantity);
        $stmtDetail->bindParam(':subtotal', $item->subtotal);
        
        if (!$stmtDetail->execute()) {
            throw new Exception('Failed to insert sale detail for product ID: ' . $item->ProdukID);
        }
        
        // b. Update stock
        $stmtStock->bindParam(':jumlah', $item->quantity);
        $stmtStock->bindParam(':produkId', $item->ProdukID);
        $stmtStock->bindParam(':jumlah_cek', $item->quantity); // Binding jumlah untuk cek Stok >= :jumlah_cek
        
        if (!$stmtStock->execute()) {
            throw new Exception('Failed to execute stock update query for product ID: ' . $item->ProdukID);
        }
        
        // c. Penting: Verifikasi bahwa stok benar-benar berkurang (rowCount > 0)
        if ($stmtStock->rowCount() === 0) {
            throw new Exception('Stock update failed (Product ID: ' . $item->ProdukID . '. Stock may be insufficient or product not found.');
        }
    }
    
    // 4. Commit transaction
    $db->commit();
    
    // Return success response
    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => 'Transaction completed successfully',
        'penjualanId' => $penjualanId,
        'totalItems' => count($data->items),
        'totalAmount' => $data->total
    ]);
    
} catch (Exception $e) {
    // Rollback transaction on any exception
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    
    // Kirim respons error yang jelas ke browser
    http_response_code(500); 
    echo json_encode([
        'success' => false,
        'message' => 'Transaction failed and rolled back. Error: ' . $e->getMessage()
    ]);
}
?>