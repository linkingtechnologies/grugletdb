"""Native semantic contract shared by planner and evaluator (port of src/Sql/SemanticProfile.php)."""
from . import values


class SemanticProfile:
    ID = 'sqlite-compatible-v1'

    @staticmethod
    def affinity(type_):
        return values.affinity(type_)

    @staticmethod
    def normalize(v):
        return values.normalize(v)

    @staticmethod
    def cast(v, type_):
        return values.cast(v, type_)

    @staticmethod
    def truth(v):
        return values.truth(v)

    @staticmethod
    def fold(v, coll):
        return values.fold(v, coll)

    @staticmethod
    def compare_with(a, b, coll):
        return values.compare_with(a, b, coll)

    @staticmethod
    def compare_affinity(a, b, aa, ba):
        return values.compare_affinity(a, b, aa, ba)
