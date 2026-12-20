-- Bind one tenant ID. Read only. Returns no customer or receipt identifiers.
WITH scope AS (SELECT CAST(? AS UNSIGNED) AS seller),
entries AS (
    SELECT e.* FROM checkout_customer_wallet_entry e JOIN scope s ON s.seller=e.tenant_id
),
balances AS (
    SELECT w.customer_id, w.balance_toman, COALESCE(SUM(e.delta_toman),0) AS expected
    FROM checkout_customer_wallet w JOIN scope s ON s.seller=w.tenant_id
    LEFT JOIN entries e ON e.customer_id=w.customer_id
    GROUP BY w.customer_id,w.balance_toman
),
documents AS (
    SELECT d.customer_id, 'purchase' AS kind, LOWER(HEX(p.invoice_id)) AS ref, p.invoice_id,
           -CAST(p.amount_toman AS DECIMAL(32,0)) AS delta
    FROM checkout_seller_payment p JOIN scope s ON s.seller=p.tenant_id
    JOIN checkout_seller_invoice i ON i.id=p.invoice_id
    JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=p.tenant_id AND d.final_price=p.amount_toman
    WHERE p.payment_id=CONCAT('wallet/',LOWER(HEX(p.invoice_id)))
    UNION ALL
    SELECT d.customer_id, 'refund', r.receipt_reference, r.invoice_id, r.amount_toman
    FROM checkout_seller_refund r JOIN scope s ON s.seller=r.tenant_id
    JOIN checkout_seller_invoice i ON i.id=r.invoice_id
    JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=r.tenant_id
    WHERE r.payment_id=CONCAT('wallet/',LOWER(HEX(r.invoice_id)))
),
differences AS (
    SELECT customer_id,kind,ref,invoice_id,delta,1 AS direction FROM documents
    UNION ALL
    SELECT customer_id,kind,reference_id,invoice_id,delta_toman,-1 FROM entries WHERE kind IN ('purchase','refund')
),
exceptions AS (
    SELECT 1 FROM differences GROUP BY customer_id,kind,ref,invoice_id,delta HAVING SUM(direction)<>0
)
SELECT (SELECT COUNT(*) FROM balances WHERE balance_toman<>expected OR balance_toman<0) AS account_errors,
       (SELECT COUNT(*) FROM exceptions) AS document_errors,
       (SELECT COALESCE(SUM(balance_toman),0) FROM balances) AS balance_toman,
       COALESCE(SUM(CASE WHEN kind='topup' THEN delta_toman ELSE 0 END),0) AS topups_toman,
       COALESCE(SUM(CASE WHEN kind='purchase' THEN -delta_toman ELSE 0 END),0) AS spending_toman,
       COALESCE(SUM(CASE WHEN kind='refund' THEN delta_toman ELSE 0 END),0) AS returns_toman
FROM entries
