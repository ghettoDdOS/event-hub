export function summarizeTraffic(samples, switches) {
  const ordered = [...samples].sort((a, b) => a.startedAt - b.startedAt);
  const errors = ordered.filter(({ ok }) => !ok).length;
  const durations = ordered
    .map(({ startedAt, finishedAt }) => finishedAt - startedAt)
    .sort((a, b) => a - b);
  const switchRequests = switches.map(
    ({ startedAt, finishedAt }) =>
      ordered.filter((sample) => sample.startedAt <= finishedAt && sample.finishedAt >= startedAt)
        .length,
  );
  const covered =
    switches.length === 2 &&
    switches[0].slot === "green" &&
    switches[1].slot === "blue" &&
    switches[0].startedAt <= switches[0].finishedAt &&
    switches[0].finishedAt < switches[1].startedAt &&
    switches[1].startedAt <= switches[1].finishedAt &&
    switchRequests.every(Boolean) &&
    [
      { after: -Infinity, before: switches[0].startedAt, slot: "blue" },
      { after: switches[0].finishedAt, before: switches[1].startedAt, slot: "green" },
      { after: switches[1].finishedAt, before: Infinity, slot: "blue" },
    ].every(({ after, before, slot }) => {
      const steady = ordered.filter(
        (sample) => sample.startedAt > after && sample.finishedAt < before,
      );
      return steady.length > 0 && steady.every((sample) => sample.slot === slot);
    });
  const maxStartGapMs = ordered
    .slice(1)
    .reduce((max, sample, index) => Math.max(max, sample.startedAt - ordered[index].startedAt), 0);
  return {
    passed: covered && errors === 0,
    requests: ordered.length,
    errors,
    switchRequests,
    maxStartGapMs,
    p95Ms: durations[Math.ceil(durations.length * 0.95) - 1] ?? null,
  };
}
