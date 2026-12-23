SELECT
    wb.ticket_number AS nomor_tiket,
    so.so_number AS nomor_so,
    so.customer_name AS nama_customer,
    tr.plate_number AS plat_nomor_truk,
    wb.net_weight_kg AS berat_bersih_kg,
    wb.status AS status_tiket,
    dn.delivery_number AS nomor_surat_jalan
FROM weighbridge_tickets AS wb
JOIN sales_orders AS so ON so.id = wb.sales_order_id
JOIN trucks AS tr ON tr.id = wb.truck_id
LEFT JOIN delivery_notes AS dn ON dn.weighbridge_ticket_id = wb.id
ORDER BY wb.id;