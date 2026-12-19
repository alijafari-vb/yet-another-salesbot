"""Executable design example only. Run with Python 3, no dependencies.
Uses an ephemeral SQLite database. No network, live service or external files.
Money in integer toman in this fixture. Time is a monotonic test sequence.
This is NOT a production migration, concurrency proof or accounting engine.
"""
import sqlite3

SCHEMA = """
PRAGMA foreign_keys=ON;
CREATE TABLE customer(
 tenant INTEGER NOT NULL, id INTEGER NOT NULL, name TEXT NOT NULL,
 PRIMARY KEY(tenant,id)
);
CREATE TABLE subscription(
 tenant INTEGER NOT NULL, id INTEGER NOT NULL, origin TEXT NOT NULL,
 PRIMARY KEY(tenant,id)
);
CREATE TABLE account_binding(
 tenant INTEGER NOT NULL, subscription_id INTEGER NOT NULL, installation TEXT NOT NULL,
 remote_id TEXT NOT NULL, username TEXT NOT NULL,
 PRIMARY KEY(tenant,subscription_id), UNIQUE(installation,remote_id),
 FOREIGN KEY(tenant,subscription_id) REFERENCES subscription(tenant,id)
);
CREATE TABLE ownership(
 tenant INTEGER NOT NULL, subscription_id INTEGER NOT NULL,
 owner INTEGER NOT NULL, start INTEGER NOT NULL, stop INTEGER,
 PRIMARY KEY(tenant,subscription_id,start), CHECK(stop IS NULL OR stop>start),
 FOREIGN KEY(tenant,subscription_id) REFERENCES subscription(tenant,id),
 FOREIGN KEY(tenant,owner) REFERENCES customer(tenant,id)
);
CREATE UNIQUE INDEX one_current ON ownership(tenant,subscription_id) WHERE stop IS NULL;
CREATE TABLE sales_order(
 tenant INTEGER NOT NULL, id INTEGER NOT NULL, debtor INTEGER NOT NULL,
 PRIMARY KEY(tenant,id), FOREIGN KEY(tenant,debtor) REFERENCES customer(tenant,id)
);
CREATE TRIGGER keep_debtor BEFORE UPDATE OF debtor ON sales_order
 WHEN OLD.debtor<>NEW.debtor BEGIN SELECT RAISE(ABORT,'historical debtor'); END;
CREATE TABLE item(
 tenant INTEGER NOT NULL, order_id INTEGER NOT NULL, line INTEGER NOT NULL,
 subscription_id INTEGER NOT NULL, kind TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount>0),
 PRIMARY KEY(tenant,order_id,line),
 FOREIGN KEY(tenant,subscription_id) REFERENCES subscription(tenant,id),
 FOREIGN KEY(tenant,order_id) REFERENCES sales_order(tenant,id)
);
-- One invoice per order in this limited example.
CREATE TABLE invoice(
 tenant INTEGER NOT NULL, id INTEGER NOT NULL, order_id INTEGER NOT NULL,
 PRIMARY KEY(tenant,id), UNIQUE(tenant,order_id),
 FOREIGN KEY(tenant,order_id) REFERENCES sales_order(tenant,id)
);
CREATE TABLE payment(
 tenant INTEGER NOT NULL, id INTEGER NOT NULL, payer INTEGER NOT NULL,
 account TEXT NOT NULL, reference TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount>0),
 PRIMARY KEY(tenant,id), UNIQUE(tenant,account,reference),
 FOREIGN KEY(tenant,payer) REFERENCES customer(tenant,id)
);
CREATE TABLE allocation(
 tenant INTEGER NOT NULL, event TEXT NOT NULL, payment_id INTEGER NOT NULL,
 invoice_id INTEGER NOT NULL, amount INTEGER NOT NULL CHECK(amount>0),
 PRIMARY KEY(tenant,event),
 FOREIGN KEY(tenant,payment_id) REFERENCES payment(tenant,id),
 FOREIGN KEY(tenant,invoice_id) REFERENCES invoice(tenant,id)
);
CREATE VIEW due AS
 SELECT i.tenant,i.id,o.debtor,
 (SELECT SUM(amount) FROM item WHERE tenant=i.tenant AND order_id=i.order_id)
 - COALESCE((SELECT SUM(amount) FROM allocation WHERE tenant=i.tenant AND invoice_id=i.id),0) AS balance
 FROM invoice i JOIN sales_order o ON o.tenant=i.tenant AND o.id=i.order_id;
CREATE TRIGGER allocation_guard BEFORE INSERT ON allocation BEGIN
 SELECT CASE WHEN NEW.amount > (SELECT amount FROM payment WHERE tenant=NEW.tenant AND id=NEW.payment_id)
 - COALESCE((SELECT SUM(amount) FROM allocation WHERE tenant=NEW.tenant AND payment_id=NEW.payment_id),0)
 THEN RAISE(ABORT,'payment capacity') END;
 SELECT CASE WHEN NEW.amount > COALESCE((SELECT balance FROM due WHERE tenant=NEW.tenant AND id=NEW.invoice_id),0)
 THEN RAISE(ABORT,'invoice capacity') END;
END;
CREATE TRIGGER frozen_a BEFORE UPDATE ON allocation BEGIN SELECT RAISE(ABORT,'immutable allocation'); END;
CREATE TRIGGER frozen_b BEFORE DELETE ON allocation BEGIN SELECT RAISE(ABORT,'immutable allocation'); END;
"""
def main():
    db=sqlite3.connect(':memory:')
    db.executescript(SCHEMA)
    sql=db.execute
    passed=[]
    def check(name, ok):
        if not ok:
            raise RuntimeError(name)
        passed.append(name)
        print('PASS', name)
    def reject(name, statement, reason):
        try:
            sql(statement)
        except sqlite3.IntegrityError as exc:
            check(name, reason in str(exc))
            return
        raise RuntimeError('Unexpected acceptance: '+name)
    sql("INSERT INTO customer VALUES (1,1,'A'),(1,2,'B'),(2,1,'C')")
    sql("INSERT INTO subscription VALUES (1,501,'import'),(1,502,'manual'),(2,501,'import')")
    sql("INSERT INTO account_binding VALUES (1,501,'panel-a','p77','original')")
    sql("INSERT INTO ownership VALUES (1,501,1,1,NULL),(1,502,1,1,NULL),(2,501,1,1,NULL)")
    check('import_without_invoice',sql('SELECT COUNT(*) FROM invoice').fetchone()==(0,))
    reject('one_current_owner',"INSERT INTO ownership VALUES (1,501,2,2,NULL)",'UNIQUE')
    sql("UPDATE account_binding SET username='changed' WHERE tenant=1 AND subscription_id=501")
    check('stable_local_binding',sql('SELECT subscription_id,remote_id FROM account_binding').fetchone()==(501,'p77'))
    sql("INSERT INTO sales_order VALUES (1,101,1),(1,102,1)")
    sql("INSERT INTO item VALUES (1,101,1,502,'purchase',300000),(1,102,1,501,'traffic',80000)")
    sql("INSERT INTO invoice VALUES (1,201,101),(1,202,102)")
    sql("INSERT INTO payment VALUES (1,301,1,'wallet','w01',100000),(1,302,1,'bank','x01',250000)")
    sql("INSERT INTO allocation VALUES (1,'a',301,201,100000),(1,'b',302,201,200000),(1,'c',302,202,50000)")
    check('many_to_many',sql('SELECT id,balance FROM due ORDER BY id').fetchall()==[(201,0),(202,30000)])
    reject('duplicate_external_reference',"INSERT INTO payment VALUES (1,303,1,'bank','x01',250000)",'UNIQUE')
    reject('overallocated_payment',"INSERT INTO allocation VALUES (1,'d',302,202,1)",'payment capacity')
    sql("INSERT INTO payment VALUES (1,303,1,'bank','x02',50000),(2,301,1,'bank','x01',50000)")
    reject('overallocated_invoice',"INSERT INTO allocation VALUES (1,'e',303,202,30001)",'invoice capacity')
    reject('cross_tenant_debtor',"INSERT INTO sales_order VALUES (2,104,2)",'FOREIGN KEY')
    reject('cross_tenant_item',"INSERT INTO item VALUES (2,101,1,501,'traffic',500)",'FOREIGN KEY')
    sql("INSERT INTO payment VALUES (2,999,1,'bank','x03',50000)")
    reject('cross_tenant_payment',"INSERT INTO allocation VALUES (1,'f',999,202,500)",'FOREIGN KEY')
    reject('allocation_edit',"UPDATE allocation SET amount=1 WHERE event='a'",'immutable')
    reject('allocation_delete',"DELETE FROM allocation WHERE event='b'",'immutable')
    with db:
        sql("UPDATE ownership SET stop=10 WHERE tenant=1 AND subscription_id=501 AND stop IS NULL")
        sql("INSERT INTO ownership VALUES (1,501,2,10,NULL)")
    reject('debtor_change',"UPDATE sales_order SET debtor=2 WHERE tenant=1 AND id=102",'historical debtor')
    sql("INSERT INTO sales_order SELECT tenant,103,owner FROM ownership WHERE tenant=1 AND subscription_id=501 AND stop IS NULL")
    sql("INSERT INTO item VALUES (1,103,1,501,'renewal',120000)")
    sql("INSERT INTO invoice VALUES (1,203,103)")
    check('debt_and_new_owner',sql('SELECT debtor,SUM(balance) FROM due WHERE tenant=1 GROUP BY debtor ORDER BY debtor').fetchall()==[(1,30000),(2,120000)])
    check('renewal_without_original_purchase',sql("SELECT kind FROM item WHERE tenant=1 AND subscription_id=501 ORDER BY order_id").fetchall()==[('traffic',),('renewal',)])
    check('no_orphans',sql('PRAGMA foreign_key_check').fetchall()==[])
    print(len(passed),'checks passed')
    db.close()
if __name__=='__main__':
    main()
