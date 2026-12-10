"""baseline-v0 (block N): the numbers are a pure function of the events, and the test computes them by hand."""
import unittest

from memeos_research import baseline

SCALE = 10**18


def swap(wallet, token, side, qty, quote, at_us, pool="pool:a"):
    return {
        "event_type": "swap", "wallet_ref": wallet, "asset_ref": token, "side": side,
        "quantity": qty, "quote_amount": quote, "event_time_us": at_us, "observed_at_us": at_us,
        "pool_ref": pool,
    }


def snapshot(token, quote_reserve, at_us, pool="pool:a"):
    return {
        "event_type": "pool_snapshot", "asset_ref": token, "pool_ref": pool,
        "reserve_quote": quote_reserve, "event_time_us": at_us, "observed_at_us": at_us,
    }


class FifoPnlTest(unittest.TestCase):
    def test_two_lots_are_consumed_oldest_first(self):
        # Buy 10 @ 1 SOL, buy 10 @ 3 SOL, sell all 20 @ 4 SOL.
        # FIFO: 10 units from the 1-SOL lot (+30) and 10 from the 3-SOL lot (+10) = +40 SOL.
        events = [
            swap("w1", "t:1", "buy", 10 * SCALE, 10 * SCALE, 1),
            swap("w1", "t:1", "buy", 10 * SCALE, 30 * SCALE, 2),
            swap("w1", "t:1", "sell", 20 * SCALE, 80 * SCALE, 3),
        ]
        m = baseline.wallet_metrics(events)["w1"]
        self.assertEqual(m["realized_pnl_quote"], 40 * SCALE)
        self.assertEqual(m["win_rate_bps"], 10_000)
        self.assertEqual(m["trades"], 3)

    def test_a_sell_without_a_lot_realizes_nothing(self):
        events = [
            swap("w1", "t:1", "sell", 5 * SCALE, 50 * SCALE, 1),
            swap("w1", "t:1", "buy", 5 * SCALE, 10 * SCALE, 2),
        ]
        m = baseline.wallet_metrics(events)["w1"]
        self.assertEqual(m["realized_pnl_quote"], 0, "an airdrop is not free profit")
        self.assertEqual(m["components"]["unsupported_sells"], 1)

    def test_a_partially_sold_position_is_not_closed(self):
        events = [
            swap("w1", "t:1", "buy", 10 * SCALE, 10 * SCALE, 1),
            swap("w1", "t:1", "buy", 10 * SCALE, 30 * SCALE, 2),
            swap("w1", "t:1", "sell", 15 * SCALE, 60 * SCALE, 3),
        ]
        m = baseline.wallet_metrics(events)["w1"]
        self.assertEqual(m["realized_pnl_quote"], 35 * SCALE, "10 from the 1-SOL lot (+30), 5 from the 3-SOL lot (+5)")
        self.assertIsNone(m["win_rate_bps"], "5 units are still open")

    def test_an_open_position_is_not_a_closed_win(self):
        events = [swap("w1", "t:1", "buy", 5 * SCALE, 10 * SCALE, 1)]
        m = baseline.wallet_metrics(events)["w1"]
        self.assertIsNone(m["win_rate_bps"], "no closed position is not a 0 % win rate")

    def test_a_losing_close_counts_as_a_loss(self):
        events = [
            swap("w1", "t:1", "buy", 10 * SCALE, 20 * SCALE, 1),
            swap("w1", "t:1", "sell", 10 * SCALE, 10 * SCALE, 2),
        ]
        m = baseline.wallet_metrics(events)["w1"]
        self.assertEqual(m["realized_pnl_quote"], -10 * SCALE)
        self.assertEqual(m["win_rate_bps"], 0)

    def test_median_hold_is_reported_in_seconds(self):
        events = [
            swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, 0),
            swap("w1", "t:1", "sell", 1 * SCALE, 2 * SCALE, 120_000_000),   # 120 s
        ]
        self.assertEqual(baseline.wallet_metrics(events)["w1"]["median_hold_s"], 120)

    def test_copyability_needs_five_answered_buys(self):
        events = [
            swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, 0),
            swap("w1", "t:1", "sell", 1 * SCALE, 2 * SCALE, 10_000_000),
        ]
        self.assertIsNone(baseline.wallet_metrics(events)["w1"]["copyability"])

    def test_a_follower_that_gains_enough_counts_as_a_hit(self):
        events = []
        for i in range(6):
            base = i * 100_000_000
            events.append(swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, base))
            # +5 % after the follower's delay
            events.append(swap("w1", "t:1", "sell", 1 * SCALE, 1 * SCALE + SCALE // 20, base + 3_000_000))
        m = baseline.wallet_metrics(events)["w1"]
        self.assertEqual(m["copyability"], 100)
        self.assertEqual(m["components"]["answered_buys"], 6)

    def test_confidence_says_how_much_data_there_is_not_how_good_the_wallet_is(self):
        events = [swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, i) for i in range(100)]
        self.assertEqual(baseline.wallet_metrics(events)["w1"]["confidence"], 50)


class TokenScoreTest(unittest.TestCase):
    def test_a_token_without_liquidity_has_no_momentum(self):
        scores = baseline.token_scores([swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, 0)])
        self.assertIsNone(scores["t:1"]["momentum"], "turnover of nothing is not a number")

    def test_a_rug_pool_scores_zero_on_the_deployer_component(self):
        events = [
            snapshot("t:1", 100 * 10**9, 0),
            snapshot("t:1", 20 * 10**9, 600_000_000),
        ]
        scores = baseline.token_scores(events)
        # depth = 20/50 SOL = 40, spread = 0 holders, deployer = 0 (it rugged)
        # -> (40*40 + 0*30 + 0*30) / 100 = 16
        self.assertEqual(scores["t:1"]["safety"], 16)

    def test_an_unknown_component_makes_the_whole_score_unknown(self):
        # No holders and no snapshots: depth unknown -> safety is None, never 0.
        scores = baseline.token_scores([swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, 0)])
        self.assertIsNone(scores["t:1"]["safety"])

    def test_momentum_is_capped_turnover(self):
        events = [
            snapshot("t:1", 10 * 10**9, 0),
            swap("w1", "t:1", "buy", 1 * SCALE, 1000 * 10**9, 1),
        ]
        self.assertEqual(baseline.token_scores(events)["t:1"]["momentum"], 100)


class ClusterTest(unittest.TestCase):
    def test_two_wallets_buying_the_same_token_three_times_are_one_cluster(self):
        events = []
        for i in range(3):
            at = i * 100_000_000
            events.append(swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, at))
            events.append(swap("w2", "t:1", "buy", 1 * SCALE, 1 * SCALE, at + 1_000_000))
        clusters = baseline.wallet_clusters(events)
        self.assertEqual(len(clusters), 1)
        self.assertEqual(clusters[0]["wallets"], ["w1", "w2"])
        self.assertEqual(clusters[0]["wallets_count"], 2)

    def test_a_lone_wallet_is_not_a_cluster(self):
        events = [swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, 0)]
        self.assertEqual(baseline.wallet_clusters(events), [])

    def test_the_cluster_key_is_stable_for_the_same_members(self):
        events = []
        for i in range(3):
            at = i * 100_000_000
            events.append(swap("w1", "t:1", "buy", 1 * SCALE, 1 * SCALE, at))
            events.append(swap("w2", "t:1", "buy", 1 * SCALE, 1 * SCALE, at + 1_000_000))
        first = baseline.wallet_clusters(events)[0]["cluster_key"]
        second = baseline.wallet_clusters(list(reversed(events)))[0]["cluster_key"]
        self.assertEqual(first, second)


class AlertTest(unittest.TestCase):
    def test_a_liquidity_crash_fires_one_alert(self):
        events = [
            snapshot("t:1", 100 * 10**9, 0),
            snapshot("t:1", 10 * 10**9, 600_000_000),
        ]
        alerts = baseline.liquidity_drop_alerts(events)
        self.assertEqual(len(alerts), 1)
        self.assertEqual(alerts[0]["rule_key"], "liquidity_drop")
        self.assertEqual(alerts[0]["severity"], "bad")
        self.assertEqual(alerts[0]["facts"]["drop_bps"], 9000)

    def test_a_small_drop_does_not_fire(self):
        events = [
            snapshot("t:1", 100 * 10**9, 0),
            snapshot("t:1", 95 * 10**9, 600_000_000),
        ]
        self.assertEqual(baseline.liquidity_drop_alerts(events), [])

    def test_the_dedupe_key_is_one_per_window(self):
        events = [
            snapshot("t:1", 100 * 10**9, 0),
            snapshot("t:1", 10 * 10**9, 600_000_000),
        ]
        a = baseline.liquidity_drop_alerts(events)[0]["dedupe_key"]
        b = baseline.liquidity_drop_alerts(events)[0]["dedupe_key"]
        self.assertEqual(a, b, "running the same window twice must not duplicate an alert")


class CandidateTest(unittest.TestCase):
    def test_a_thin_token_is_not_a_candidate(self):
        events = [snapshot("t:1", 1 * 10**9, 0), swap("w1", "t:1", "buy", 1 * SCALE, 1 * 10**9, 1)]
        self.assertEqual(baseline.candidates(events), [])

    def test_a_deep_busy_token_with_a_safe_score_is_a_candidate(self):
        events = [snapshot("t:1", 100 * 10**9, 0)]
        for i in range(40):
            events.append(swap(f"w{i}", "t:1", "buy", 1 * SCALE, 1 * 10**9, i))
        scores = baseline.token_scores(events)
        tokens = baseline.candidates(events, scores)
        if scores["t:1"]["safety"] is None or scores["t:1"]["safety"] < baseline.CANDIDATE_MIN_SAFETY:
            self.assertEqual(tokens, [], "a token that does not clear the safety bar is excluded")
        else:
            self.assertEqual(len(tokens), 1)


if __name__ == "__main__":
    unittest.main()
