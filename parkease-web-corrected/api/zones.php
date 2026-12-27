<?php
require __DIR__ . '/../db.php';

$sql = "SELECT z.zone_id AS id,
               z.zone_name AS name,
               z.location AS location,
               z.vehicle_type AS vehicleType,
               z.total_slots AS totalSlots,
               SUM(CASE WHEN s.status = 'free' THEN 1 ELSE 0 END) AS freeSlots,
               SUM(CASE WHEN s.vehicle_type = 'two_wheeler' THEN 1 ELSE 0 END) AS twoWheelerTotal,
               SUM(CASE WHEN s.vehicle_type = 'two_wheeler' AND s.status = 'free' THEN 1 ELSE 0 END) AS twoWheelerFree,
               SUM(CASE WHEN s.vehicle_type = 'four_wheeler' THEN 1 ELSE 0 END) AS fourWheelerTotal,
               SUM(CASE WHEN s.vehicle_type = 'four_wheeler' AND s.status = 'free' THEN 1 ELSE 0 END) AS fourWheelerFree
        FROM zones z
        LEFT JOIN slots s ON s.zone_id = z.zone_id
        GROUP BY z.zone_id, z.zone_name, z.location, z.vehicle_type, z.total_slots
        ORDER BY z.zone_id ASC";

$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as &$row) {
    $row['id'] = (int) $row['id'];
    $row['vehicleType'] = $row['vehicleType'] ?: 'both';
    $row['totalSlots'] = (int) $row['totalSlots'];
    $row['freeSlots'] = (int) $row['freeSlots'];
    $row['twoWheelerTotal'] = (int) $row['twoWheelerTotal'];
    $row['twoWheelerFree'] = (int) $row['twoWheelerFree'];
    $row['fourWheelerTotal'] = (int) $row['fourWheelerTotal'];
    $row['fourWheelerFree'] = (int) $row['fourWheelerFree'];
}

echo json_encode($rows);
