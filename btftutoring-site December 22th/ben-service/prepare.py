"""Derive the Table 2 profile from the pinned upstream config, preserving model paths."""
import configparser
import pathlib
import sys

OVERRIDES = {
    "models": {"name": "BEN MiniBridge Intermediate", "use_bba": "False", "consult_bba": "False", "use_bba_rollout": "False", "use_bba_to_count_aces": "False", "matchpoint": "True"},
    "bidding": {"verbose": "False", "use_biddingquality": "False", "use_probability": "False"},
    "lead": {"double_dummy": "False", "lead_accept_nn": "0", "min_opening_leads": "1"},
    "cardplay": {"verbose": "False", "sample_hands_play": "12", "min_sample_hands_play": "4", "min_sample_hands_play_bad": "2", "sample_boards_for_play": "256", "max_unknown_cards_for_sampling": "0", "claim": "False", "use_biddinginfo": "False", "use_biddingquality_in_eval": "False", "use_suitc": "False", "force_suitc": "False", "check_remaining_cards": "14", "check_discard": "False"},
    "sampling": {"lead_accept_threshold": "0", "lead_accept_threshold_partner_trust": "0", "bidding_threshold_sampling": "0", "bid_accept_play_threshold": "0", "bid_extend_play_threshold": "0", "play_accept_threshold_opponents": "0", "play_accept_threshold_partner": "0", "play_accept_threshold_declarer": "0", "sample_hands_opening_lead": "12", "sample_boards_for_auction_opening_lead": "256"},
    "pimc": {"pimc_use_declaring": "False", "pimc_use_defending": "False", "pimc_use_discarding": "False"},
    "ace": {"ace_use_declaring": "False", "ace_use_defending": "False"},
    "dds": {"dds_max_threads": "1"},
}


def prepare(root):
    root = pathlib.Path(root)
    config = configparser.ConfigParser(interpolation=None)
    config.read(root / "src/config/default_api.conf")
    if not config.has_section("cardplay"):
        raise RuntimeError("BEN base configuration missing")
    for section, options in OVERRIDES.items():
        if not config.has_section(section):
            config.add_section(section)
        for key, value in options.items():
            config.set(section, key, value)
    destination = root / "src/config/minibridge.conf"
    with destination.open("w", encoding="utf-8") as file:
        config.write(file)
    # MiniBridge has no auction evidence: turn off bid-based weighting as well as HCP/shape inference.
    # The structural ctx still identifies the chosen contract/declarer to BEN's REST API.
    source_path = root / "src/sample.py"
    source = source_path.read_text(encoding="utf-8")
    signature = "    def get_bid_scores(self, nesw_i, partner, auction, vuln, sample_hands, models):"
    if source.count(signature) != 1:
        raise RuntimeError("Pinned BEN sampler signature changed")
    source = source.replace(signature, signature + "\n        if not self.use_biddinginfo:\n            return np.ones(sample_hands.shape[0], dtype=np.float32)")
    source_path.write_text(source, encoding="utf-8")
    return destination


if __name__ == "__main__":
    prepare(sys.argv[1])
