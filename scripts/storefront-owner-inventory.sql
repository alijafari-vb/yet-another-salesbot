-- Read only. A historical key does not establish identity or eligibility for a claim.
-- Run after the additive storefront schema upgrade. Do not export individual keys.
SELECT history.tenant_id, COUNT(*) AS web_keys_with_history,
       COUNT(owner.account_id) AS claimed,
       SUM(local.id IS NOT NULL) AS native_accounts,
       SUM(owner.account_id IS NULL AND local.id IS NULL) AS unclassified
FROM (
    SELECT tenant_id,customer_id FROM checkout_draft WHERE customer_id LIKE 'web:%'
    UNION SELECT tenant_id,customer_id FROM checkout_subscription_snapshot WHERE customer_id LIKE 'web:%'
    UNION SELECT tenant_id,customer_id FROM checkout_loyalty_entry WHERE customer_id LIKE 'web:%'
    UNION SELECT tenant_id,customer_id FROM storefront_ticket WHERE customer_id LIKE 'web:%'
    UNION SELECT tenant_id,web_customer FROM checkout_identity_link
) AS history
LEFT JOIN storefront_legacy_owner owner
    ON owner.tenant_id=history.tenant_id AND owner.customer=history.customer_id
LEFT JOIN storefront_account local
    ON history.customer_id=CONCAT('web:',SHA2(CONCAT('["account",',history.tenant_id,',"',LOWER(HEX(local.id)),'"]'),256))
GROUP BY history.tenant_id;
