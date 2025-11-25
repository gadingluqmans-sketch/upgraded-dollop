<?php
// config/database.php
class Database {
    private $host = "localhost";
    private $db_name = "kasir_app";
    private $username = "root";
    private $password = "";
    public $conn;

    public function getConnection() {
        $this->conn = null;
        try {
            $this->conn = new PDO(
                "mysql:host=" . $this->host . ";dbname=" . $this->db_name,
                $this->username,
                $this->password
            );
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->exec("set names utf8");
        } catch(PDOException $e) {
            echo "Connection Error: " . $e->getMessage();
        }
        return $this->conn;
    }
}

// api/products.php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

include_once '../config/database.php';

$database = new Database();
$db = $database->getConnection();

$action = isset($_GET['action']) ? $_GET['action'] : 'list';

switch($action) {
    case 'list':
        $query = "SELECT * FROM produk ORDER BY NamaProduk";
        $stmt = $db->prepare($query);
        $stmt->execute();
        
        $products = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $products[] = $row;
        }
        echo json_encode($products);
        break;
        
    case 'get':
        $id = isset($_GET['id']) ? $_GET['id'] : die();
        $query = "SELECT * FROM produk WHERE ProdukID = ?";
        $stmt = $db->prepare($query);
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
        break;
}

// api/customers.php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

include_once '../config/database.php';

$database = new Database();
$db = $database->getConnection();

$query = "SELECT * FROM pelanggan ORDER BY NamaPelanggan";
$stmt = $db->prepare($query);
$stmt->execute();

$customers = [];
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $customers[] = $row;
}
echo json_encode($customers);

// api/checkout.php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

include_once '../config/database.php';

$database = new Database();
$db = $database->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents("php://input"));
    
    if (!empty($data->items) && !empty($data->total)) {
        try {
            $db->beginTransaction();
            
            // Insert into penjualan
            $query = "INSERT INTO penjualan (TanggalPenjualan, TotalHarga, PelangganID) 
                      VALUES (CURDATE(), :total, :pelangganId)";
            $stmt = $db->prepare($query);
            $stmt->execute([
                ':total' => $data->total,
                ':pelangganId' => $data->pelangganId ?? null
            ]);
            
            $penjualanId = $db->lastInsertId();
            
            // Insert details and update stock
            $queryDetail = "INSERT INTO detailpenjualan 
                            (PenjualanID, ProdukID, JumlahProduk, Subtotal) 
                            VALUES (:penjualanId, :produkId, :jumlah, :subtotal)";
            $stmtDetail = $db->prepare($queryDetail);
            
            $queryUpdateStock = "UPDATE produk 
                                 SET Stok = Stok - :jumlah 
                                 WHERE ProdukID = :produkId AND Stok >= :jumlah";
            $stmtStock = $db->prepare($queryUpdateStock);
            
            foreach ($data->items as $item) {
                // Insert detail
                $stmtDetail->execute([
                    ':penjualanId' => $penjualanId,
                    ':produkId' => $item->ProdukID,
                    ':jumlah' => $item->quantity,
                    ':subtotal' => $item->subtotal
                ]);
                
                // Update stock
                $stmtStock->execute([
                    ':jumlah' => $item->quantity,
                    ':produkId' => $item->ProdukID
                ]);
                
                // Check if stock was actually updated
                if ($stmtStock->rowCount() === 0) {
                    throw new Exception("Insufficient stock for product ID: " . $item->ProdukID);
                }
            }
            
            $db->commit();
            
            echo json_encode([
                'success' => true,
                'message' => 'Transaction successful',
                'penjualanId' => $penjualanId
            ]);
            
        } catch (Exception $e) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    } else {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Invalid data'
        ]);
    }
}

// api/sales.php - Get sales history
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

include_once '../config/database.php';

$database = new Database();
$db = $database->getConnection();

$query = "SELECT p.*, pel.NamaPelanggan 
          FROM penjualan p
          LEFT JOIN pelanggan pel ON p.PelangganID = pel.PelangganID
          ORDER BY p.TanggalPenjualan DESC, p.PenjualanID DESC
          LIMIT 50";
$stmt = $db->prepare($query);
$stmt->execute();

$sales = [];
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $sales[] = $row;
}
echo json_encode($sales);
?>