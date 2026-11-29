"""Read-only HAP inventory snapshots; never refresh timestamps of retained values."""
import re


def serial_from_name(name):
    match = re.search(r'\b(IB\d+)\b', name or '', re.I)
    return match.group(1).upper() if match else None


def deduplicate(records):
    groups = {}
    for record in records:
        # HAP ID may change after a HomeKit reset. Prefer an owned connection,
        # then an available bridge over an obsolete externally paired record.
        key = serial_from_name(record.get('name')) or record['id']
        rank = lambda r: (bool(r.get('owned')), bool(r.get('managed')), not bool(r.get('paired')), not bool(r.get('offline')))
        if key not in groups or rank(record) >= rank(groups[key]):
            groups[key] = record
    return list(groups.values())


METRICS = ('temperature', 'target_temperature', 'humidity', 'heating_state', 'target_state', 'battery', 'low_battery')


def retain(previous, current):
    now = current['observed_at']
    def key(a):
        return (a.get('serial') or str(a['aid']), a.get('service_type'), a['iid'])
    old = {key(a): a for a in previous.get('accessories', [])}
    merged = []
    for a in current['accessories']:
        p = old.pop(key(a), {})
        fields_at = dict(p.get('field_observed_at', {}))
        out = dict(p, **a)
        for field in METRICS:
            if field in a:
                fields_at[field] = now
        out.update(observed_at=now, field_observed_at=fields_at, missing=False)
        merged.append(out)
    for a in old.values():
        merged.append(dict(a, missing=True))
    return dict(current, accessories=merged, current_count=len(current['accessories']))
