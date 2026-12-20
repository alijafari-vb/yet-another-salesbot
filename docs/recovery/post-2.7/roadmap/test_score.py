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
