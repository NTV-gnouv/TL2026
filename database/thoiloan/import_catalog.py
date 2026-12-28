"""Write an import transaction to stdout for the MariaDB CLI."""

import json
import sys
from pathlib import Path

SOURCES = {
    "building": (
        "TownHall", "Resource", "Storage", "Barrack", "ArmyCamp",
        "Defence", "Wall", "Trap", "ClanCastle", "Laboratory", "SpellFactory",
        "Decoration", "KingQueenBuilding", "DarkFactory", "GuardianHouse",
    ),
    "troop": ("Troop2",),
    "spell": ("SpellLevel",),
    "obstacle": ("Obstacle",),
}
RULES = (
    "BuildCap", "BuilderHut", "TroopBase", "SpellBase",
    "TownHallRequire", "SingleBattle", "TrophyBoard", "WarClan",
    "InitGame", "SingleBattleTemp", "SingleBattleBonus", "BonusBattle",
    "FindPrice", "ShieldPrice", "LevelUser", "Achivement", "NewUserQuest",
    "NewUserQuest2", "NewUserQuest3", "DailyQuest", "SideQuest",
    "SideQuestReward", "ClanQuest", "VicStar", "ClanTournament",
    "ClanTournamentTime", "ClanSkill", "KingQueen", "GuardianHouse",
    "SkillHero", "Skill", "SummonTroop", "TroopElixir", "TroopReduce",
    "Gem", "GemSupport", "Equipment", "Item", "ItemBuff", "Theme",
    "EnchasingGemDeco", "DecoDiscount", "Weapon", "DefenceBase",
    "Arena", "Arena2", "ResourcefulIsland", "RockMaze", "WorldMap", "IslandMap", "Uranium",
    "Event", "EventConfig", "EventTet2020", "MiniEvents", "GuideEvents",
    "OnlineGift", "TownHallGift", "RoseEventGift", "RoseEventGift2",
)


def load(source_directory, name):
    return json.loads((source_directory / (name + ".json")).read_text(encoding="utf-8-sig"))


def literal(value):
    return "CONVERT(X'" + value.encode("utf-8").hex() + "' USING utf8mb4)"


def payload(value):
    return literal(json.dumps(value, ensure_ascii=False, separators=(",", ":"), allow_nan=False))


def starter_seed(entries, init_game):
    # The recovered 42x42 TMX accommodates the full InitGame footprint.
    size = 42
    code = literal("apk_7_6_12")
    player = init_game["player"]
    yield (
        "INSERT INTO starter_templates VALUES "
        f"({code}, {size}, {size}, {int(player['gold'])}, {int(player['elixir'])}, "
        f"{int(player['darkElixir'])}, {int(player['coin'])}, {int(player['builderNumber'])}) "
        "ON DUPLICATE KEY UPDATE map_width = VALUES(map_width), map_height = VALUES(map_height), "
        "gold = VALUES(gold), elixir = VALUES(elixir), dark_elixir = VALUES(dark_elixir), "
        "premium_g = VALUES(premium_g), builder_count = VALUES(builder_count);"
    )
    yield f"DELETE FROM starter_objects WHERE template_code = {code};"
    occupied = set()
    objects = [("building", name, obj) for name, obj in init_game["map"].items()]
    objects.extend(("obstacle", obj["type"], obj) for obj in init_game["obs"].values())
    for category, name, obj in objects:
        x, y = int(obj["posX"]), int(obj["posY"])
        _, attributes = entries[(category, name, 1)]
        width, height = int(attributes["width"]), int(attributes["height"])
        tiles = {(a, b) for a in range(x, x + width) for b in range(y, y + height)}
        if width < 1 or height < 1 or min(x, y) < 0 or x + width > size or y + height > size or tiles & occupied:
            raise ValueError(f"Invalid starter footprint: {name} ({x}, {y})")
        occupied.update(tiles)
        yield f"INSERT INTO starter_objects VALUES ({code}, {literal(category)}, {literal(name)}, 1, {x}, {y});"


def campaign_seed(stages, trial_armies):
    for key, stage in stages.items():
        level = int(key)
        if level != stage["level"]:
            raise ValueError(f"Campaign level mismatch: {key}")
        army = payload(trial_armies[key]) if key in trial_armies else "NULL"
        yield (
            "INSERT INTO campaign_stages (id, gold_reward, elixir_reward, display_code, trial_army) VALUES "
            f"({level}, {int(stage['gold'])}, {int(stage['elixir'])}, {literal(stage['name'])}, {army}) "
            "ON DUPLICATE KEY UPDATE gold_reward = VALUES(gold_reward), elixir_reward = VALUES(elixir_reward), "
            "display_code = VALUES(display_code), trial_army = VALUES(trial_army);"
        )


def main():
    source_directory = Path(sys.argv[1])
    entries = {}
    for category, sources in SOURCES.items():
        for source in sources:
            data = load(source_directory, source)
            if source == "GuardianHouse":
                data = data["GuardianHouse"]
            for code, levels in data.items():
                for level, attributes in levels.items():
                    key = (category, code, int(level))
                    if key in entries or int(level) < 1 or not isinstance(attributes, dict):
                        raise ValueError(f"Invalid or duplicate catalog entry: {key}")
                    entries[key] = (source + ".json", attributes)

    builder_hut = load(source_directory, "BuilderHut")["BDH_1"]["1"]
    entries[("building", "BDH_1", 1)] = ("BuilderHut.json", builder_hut)
    rules = {name: load(source_directory, name) for name in RULES}

    print("USE thoiloan_server; START TRANSACTION;")
    for (category, code, level), (source, attributes) in sorted(entries.items()):
        values = ", ".join([literal(category), literal(code), str(level), literal(source), payload(attributes)])
        print("INSERT INTO catalog_entries (category, code, level, source_file, attributes) "
              f"VALUES ({values}) ON DUPLICATE KEY UPDATE source_file = VALUES(source_file), "
              "attributes = VALUES(attributes);")
    for name, attributes in rules.items():
        print(f"INSERT INTO catalog_rules (code, attributes) VALUES ({literal(name)}, {payload(attributes)}) "
              "ON DUPLICATE KEY UPDATE attributes = VALUES(attributes);")
    print(*starter_seed(entries, rules["InitGame"]), sep="\n")
    print(*campaign_seed(rules["SingleBattle"], rules["SingleBattleTemp"]), sep="\n")
    print("COMMIT;")


if __name__ == "__main__":
    main()
