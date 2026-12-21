import unittest

import score


class RoadmapTests(unittest.TestCase):
    def setUp(self):
        self.rows, self.checks, self.evidence = score.load()
        self.data = self.rows, self.checks, self.evidence
        self.weights = score.compute(*self.data)
        self.versions = score.read("versions", "id title includes gate status proof")
        self.proof = {e["key"]:e for e in self.evidence}

    def groups(self):
        return list(score.releases(self.checks, self.proof, self.versions))

    def test_partition(self):
        self.assertEqual(len(self.rows), 51 + 8)
        self.assertEqual(len(self.checks), 217)
        self.assertEqual(len(self.groups()), 12)
        self.assertEqual(sum(sum(self.weights[c["id"]] for c in cs)
                             for v,cs in self.groups()), 10000)
        self.assertEqual(len(self.weights), len(self.checks))

    def test_deterministic(self):
        self.assertEqual(score.compute(self.rows[::-1], self.checks[::-1], self.evidence),
                         self.weights)

    def test_missing_row(self):
        self.rows.pop()
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_duplicate_check(self):
        self.checks.append(self.checks[0])
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_missing_trace(self):
        for r in self.rows:
            r["trace"] = r["trace"].replace("U19", "omitted")
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_cycle(self):
        self.rows[0]["needs"] = self.rows[0]["id"]
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_invalid_units(self):
        self.checks[0]["units"] = "0"
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_missing_proof(self):
        next(c for c in self.checks if c["state"]=="PASS")["proof"] = "-"
        self.assertRaises(ValueError, score.compute, *self.data)

    def test_assignment(self):
        self.versions.pop()
        self.assertRaises(ValueError, self.groups)

    def test_duplicate_release(self):
        self.versions[1]["includes"] += ",B04"
        self.assertRaises(ValueError, self.groups)

    def test_no_staging_proof(self):
        self.versions[0].update(status="ACCEPTED", proof="-")
        self.assertRaises(ValueError, self.groups)

    def test_cannot_accept_partial(self):
        for c in self.groups()[0][1]:
            c["state"] = "OPEN"
        self.versions[0].update(status="ACCEPTED", proof="u9")
        self.assertRaises(ValueError, self.groups)

    def test_regression(self):
        c = next(c for c in self.checks if c["state"]=="PASS")
        earned = sum(self.weights[x["id"]] for x in self.checks if x["state"]=="PASS")
        before = score.render(*self.data, self.weights)
        c["state"] = "FAIL"
        after = score.render(*self.data, score.compute(*self.data))
        self.assertEqual(before[2], after[2])
        self.assertIn(score.pct(earned - self.weights[c["id"]]) + "% /", after[1])

    def packages(self, batches):
        return list(score.packages(self.groups(), self.proof, batches))

    def test_package_partition(self):
        batches = score.read("batches", "id title stages gate status proof")
        groups = self.packages(batches)
        self.assertEqual(len(groups), 5)
        ids = [c['id'] for _, cs in groups for c in cs]
        self.assertCountEqual(ids, list(self.weights))
        self.assertEqual(sum(self.weights[k] for k in ids), 10000)
        self.assertRaises(ValueError, self.packages, batches[:-1])
        batches[2]["stages"] = "STG-04,STG-06"
        self.assertRaises(ValueError, self.packages, batches)

    def test_package_proof_and_candidate(self):
        batches = score.read("batches", "id title stages gate status proof")
        batches[1].update(status="ACCEPTED", proof="-")
        self.assertRaises(ValueError, self.packages, batches)
        batches[1]["proof"] = "stg02r3"
        next(c for c in self.checks if c["id"] == "B05.04")["state"] = "OPEN"
        self.assertRaises(ValueError, self.packages, batches)
        for c in self.checks:
            c["state"] = "PASS"
        for v in self.versions[1:4]:
            v.update(status="ACCEPTED", proof="stg02r3")
        self.assertEqual(self.packages(batches)[1][0]["status"], "ACCEPTED")
        self.versions[2]["proof"] = "stg01r2"
        self.assertRaises(ValueError, self.packages, batches)

    def test_incomplete_cannot_be_ready(self):
        self.versions[2]["status"] = "READY"
        for c in self.checks:
            if c["id"] == "A05.02":
                c["state"] = "RECHECK"
        self.assertRaises(ValueError, self.groups)

    def test_12_frozen_rebase(self):
        base = {r["id"]: int(r["earned_bp"]) for r in score.read("baseline", "id earned_bp")}
        self.assertEqual((len(base), sum(base.values()), sum(v > 0 for v in base.values())), (217, 2951, 69))
        for key in "A01.02 A04.01 A04.02 A04.03 A04.05 A05.02 A05.03 A05.04 A06.04 A10.02".split():
            self.assertEqual(base[key], 0)

    def test_owner_identity_is_scored_once(self):
        item = next(c for c in self.checks if c["id"] == "M02.02")
        self.assertEqual(self.weights[item["id"]], 97)
        item.update(state="RECHECK", proof="stg02r3")
        _, pending, fingerprint = score.render(*self.data, self.weights)
        item["state"] = "PASS"
        _, passed, after = score.render(*self.data, self.weights)
        self.assertEqual(fingerprint, after)
        def points(summary):
            return int(summary.split(" | ")[1].split("%")[0].replace(".", ""))
        self.assertEqual(points(passed) - points(pending), 97)
        item["acceptance"] += " modified"
        _, unchanged, changed = score.render(*self.data, self.weights)
        self.assertEqual(unchanged, passed)
        self.assertNotEqual(changed, fingerprint)

    def test_package_gate_is_fingerprinted(self):
        from unittest.mock import patch
        original = score.read
        def changed(name, columns):
            rows = original(name, columns)
            if name == 'batches':
                rows[1]['gate'] += ' modified'
            return rows
        before = score.render(*self.data, self.weights)
        with patch.object(score, 'read', changed):
            after = score.render(*self.data, self.weights)
        self.assertNotEqual(before[2], after[2])
        self.assertEqual(before[1], after[1])
