import type { IGenealogyFamily, IGenealogyPerson } from '@typings';

/**
 * Layout of a family tree.
 *
 * There is no graph library behind this on purpose. A family tree is not a
 * general graph: it has strict generation layers, couples that must sit next
 * to each other, and children that hang below the pair rather than below one
 * parent. General purpose layouts (force directed, or the layered layouts of
 * ELK and Cytoscape) have to be fought into that shape, and they pull in a
 * large dependency to do it. The rules below are few enough to write out, and
 * writing them out is what makes multiple marriages and half siblings fall
 * out correctly instead of needing special cases.
 *
 * The result is plain geometry. Nothing here touches the DOM, so it can be
 * reasoned about, and changed, on its own.
 */

/** Size of a person card, in pixels. */
export const CARD_WIDTH = 168;
export const CARD_HEIGHT = 104;

/** Horizontal gap between two cards. */
const GAP_X = 26;

/** Extra gap between two people who are not partners. */
const GAP_GROUP = 44;

/** Vertical distance between the top of one generation and the next. */
const GAP_Y = 92;

export type LayoutNode = {
  id: number;
  person: IGenealogyPerson;
  /** Generation, 0 is the oldest one drawn */
  gen: number;
  x: number;
  y: number;
};

/** The horizontal bar drawn between two partners. */
export type CoupleLink = {
  familyId: number;
  x1: number;
  x2: number;
  y: number;
  /** Where the line down to the children starts */
  joint: { x: number; y: number };
  /** Drawn dashed when the partnership ended */
  divorced: boolean;
};

/** The lines from a family down to its children. */
export type ChildLink = {
  familyId: number;
  /** SVG path from the family joint to the top of the child card */
  path: string;
  childId: number;
};

export type Layout = {
  nodes: LayoutNode[];
  byId: Map<number, LayoutNode>;
  couples: CoupleLink[];
  children: ChildLink[];
  width: number;
  height: number;
};

/**
 * Lay out a set of people and families.
 */
export function layout(
  people: IGenealogyPerson[],
  families: IGenealogyFamily[],
  rootId?: number | null,
): Layout {
  const present = new Set(people.map((p) => p.id));

  // Only the parts of a family whose people we actually have
  const fams = families
    .map((f) => ({
      ...f,
      spouses: f.spouses.filter((id) => present.has(id)),
      children: f.children.filter((id) => present.has(id)),
    }))
    .filter((f) => f.spouses.length + f.children.length > 0);

  const gen = assignGenerations(people, fams);
  const root = resolveRoot(people, fams, gen, rootId);
  const order = orderGenerations(people, fams, gen, root);
  const nodes = assignCoordinates(people, fams, gen, order);

  return buildLinks(nodes, fams);
}

/**
 * Put every person on a generation.
 *
 * A child is at least one below each of its parents, and two partners are
 * always on the same row. Both rules are applied repeatedly until nothing
 * moves, which settles trees where a person married into an older or younger
 * branch. The iteration count is bounded, so a tree that contradicts itself
 * (which real data occasionally does) still produces a drawing.
 */
function assignGenerations(people: IGenealogyPerson[], families: IGenealogyFamily[]): Map<number, number> {
  const gen = new Map<number, number>(people.map((p) => [p.id, 0]));
  const limit = Math.min(people.length + 2, 300);

  for (let round = 0; round < limit; round++) {
    let moved = false;

    for (const family of families) {
      // Partners share a row
      if (family.spouses.length > 1) {
        const top = Math.max(...family.spouses.map((id) => gen.get(id) ?? 0));
        for (const id of family.spouses) {
          if ((gen.get(id) ?? 0) !== top) {
            gen.set(id, top);
            moved = true;
          }
        }
      }

      // Children sit below every parent
      const parentGen = family.spouses.length
        ? Math.max(...family.spouses.map((id) => gen.get(id) ?? 0))
        : -1;

      if (parentGen >= 0) {
        for (const id of family.children) {
          if ((gen.get(id) ?? 0) < parentGen + 1) {
            gen.set(id, parentGen + 1);
            moved = true;
          }
        }
      }
    }

    if (!moved) break;
  }

  return compactGenerations(gen, families);
}

/**
 * Pull everybody as far down as their children allow.
 *
 * The rule above only says a child is *below* its parents, which leaves a
 * grandparent floating three rows above their grandchild whenever some other
 * branch of the tree happens to be deeper. Moving each person to just above
 * their own children closes those gaps, which is what puts a couple directly
 * over the child they are drawn to.
 */
function compactGenerations(
  gen: Map<number, number>,
  families: IGenealogyFamily[],
): Map<number, number> {
  const childrenOf = buildChildren(families);
  const parentsOf = buildParents(families);
  const partnersOf = buildPartners(families);

  const familyChildren = families
    .filter((family) => family.children.length > 1)
    .map((family) => [family.id, family.children] as const);

  for (let round = 0; round < 8; round++) {
    let moved = false;

    // Youngest first, so a person is settled before their parents are
    const order = [...gen.keys()].sort((a, b) => (gen.get(b) ?? 0) - (gen.get(a) ?? 0));

    for (const id of order) {
      const children = childrenOf.get(id) ?? [];
      if (!children.length) continue;

      const lowest = Math.min(...children.map((c) => gen.get(c) ?? 0)) - 1;
      if (lowest > (gen.get(id) ?? 0)) {
        gen.set(id, lowest);
        moved = true;
      }
    }

    // Siblings share a row. Somebody without children of their own has
    // nothing pulling them down, so without this a brother stays a row above
    // the sister who married into a younger generation.
    for (const [, children] of familyChildren) {
      const deepest = Math.max(...children.map((c) => gen.get(c) ?? 0));

      for (const child of children) {
        if ((childrenOf.get(child) ?? []).length) continue;

        if ((gen.get(child) ?? 0) < deepest) {
          gen.set(child, deepest);
          moved = true;
        }
      }
    }

    // Partners share a row again after the move
    for (const [id, partners] of partnersOf) {
      const top = Math.max(gen.get(id) ?? 0, ...partners.map((p) => gen.get(p) ?? 0));
      for (const member of [id, ...partners]) {
        if ((gen.get(member) ?? 0) !== top) {
          gen.set(member, top);
          moved = true;
        }
      }
    }

    // And a child is still below every one of its parents
    for (const [child, parents] of parentsOf) {
      const floor = Math.max(...parents.map((p) => gen.get(p) ?? 0)) + 1;
      if ((gen.get(child) ?? 0) < floor) {
        gen.set(child, floor);
        moved = true;
      }
    }

    if (!moved) break;
  }

  return gen;
}

/**
 * Pick the person the drawing is built around.
 *
 * A family tree reads best when it is anchored: one person at the bottom and
 * their ancestry fanning out above them, which is how every genealogy program
 * draws it. Without an explicit choice the anchor is the person with the most
 * ancestors in the set, which in practice is whoever the tree was researched
 * for.
 */
function resolveRoot(
  people: IGenealogyPerson[],
  families: IGenealogyFamily[],
  gen: Map<number, number>,
  preferred?: number | null,
): number | null {
  if (!people.length) return null;
  if (preferred && people.some((p) => p.id === preferred)) return preferred;

  const parentsOf = buildParents(families);

  const ancestorCount = (id: number): number => {
    const seen = new Set<number>([id]);
    const queue = [id];

    while (queue.length) {
      for (const parent of parentsOf.get(queue.shift()!) ?? []) {
        if (!seen.has(parent)) {
          seen.add(parent);
          queue.push(parent);
        }
      }
    }

    return seen.size;
  };

  // Only the youngest generations can be the anchor, which also keeps this
  // from walking the ancestry of everybody in a large tree.
  const youngest = Math.max(...people.map((p) => gen.get(p.id) ?? 0));
  const candidates = people.filter((p) => (gen.get(p.id) ?? 0) >= youngest - 1);

  let best = candidates[0] ?? people[0];
  let bestScore = -1;

  for (const person of candidates) {
    const score = ancestorCount(person.id);
    if (score > bestScore || (score === bestScore && (gen.get(person.id) ?? 0) > (gen.get(best.id) ?? 0))) {
      best = person;
      bestScore = score;
    }
  }

  return best.id;
}

/**
 * Decide the left to right order of every generation.
 *
 * The order comes from walking the family outward from the anchor: the person,
 * their partners, their siblings, then their father's line and their mother's
 * line, each walked to the end before the next is begun. Because a branch is
 * finished before the next one starts, everybody who belongs together ends up
 * together, and the lines between the generations stay short.
 *
 * Sorting each generation by the average position of its parents instead —
 * the usual way to untangle a layered graph — is what makes a family tree look
 * shredded: it is free to interleave two branches whenever that happens to
 * reduce crossings, and a reader loses the thread.
 */
function orderGenerations(
  people: IGenealogyPerson[],
  families: IGenealogyFamily[],
  gen: Map<number, number>,
  root: number | null,
): Map<number, number[]> {
  const present = new Set(people.map((p) => p.id));
  const parentsOf = buildParents(families);
  const childrenOf = buildChildren(families);
  const partnersOf = buildPartners(families);

  const buckets = new Map<number, number[]>();
  const seen = new Set<number>();

  const emit = (id: number) => {
    if (seen.has(id) || !present.has(id)) return;

    seen.add(id);
    const g = gen.get(id) ?? 0;
    if (!buckets.has(g)) buckets.set(g, []);
    buckets.get(g)!.push(id);
  };

  /** A person together with their partners, so a couple is never split up. */
  const unit = (id: number) => {
    emit(id);
    for (const partner of partnersOf.get(id) ?? []) emit(partner);
  };

  const walkedUp = new Set<number>();
  const walkedDown = new Set<number>();

  /** The person, their siblings, and everything above them. */
  const up = (id: number) => {
    if (walkedUp.has(id)) return;
    walkedUp.add(id);

    unit(id);

    // Siblings belong beside the person, not at the end of the row. This has
    // to cover the partners too: a wife's brother is nobody's sibling from
    // the husband's side, and looking only at the husband left him to be
    // picked up by the leftover pass, half a canvas away from his sister.
    for (const member of [id, ...(partnersOf.get(id) ?? [])]) {
      for (const parent of parentsOf.get(member) ?? []) {
        for (const sibling of childrenOf.get(parent) ?? []) unit(sibling);
      }
    }

    // The father's line to its end, then the mother's, then the same for
    // each partner, so no two lines are interleaved.
    for (const member of [id, ...(partnersOf.get(id) ?? [])]) {
      for (const parent of parentsOf.get(member) ?? []) up(parent);
    }
  };

  /** Everything below a person. */
  const down = (id: number) => {
    if (walkedDown.has(id)) return;
    walkedDown.add(id);

    unit(id);

    for (const member of [id, ...(partnersOf.get(id) ?? [])]) {
      for (const child of childrenOf.get(member) ?? []) {
        unit(child);
        down(child);
      }
    }
  };

  if (null !== root) {
    up(root);
    down(root);
  }

  // Anybody the walk could not reach, oldest first so their own ancestry is
  // laid out before their descendants are.
  const rest = people
    .filter((p) => !seen.has(p.id))
    .sort((a, b) => (gen.get(a.id) ?? 0) - (gen.get(b.id) ?? 0) || a.id - b.id);

  for (const person of rest) {
    up(person.id);
    down(person.id);
  }

  const out = new Map<number, number[]>();
  for (const g of [...buckets.keys()].sort((a, b) => a - b)) {
    out.set(g, buckets.get(g)!);
  }

  return out;
}

/** Partners of each person, across all their families. */
function buildPartners(families: IGenealogyFamily[]): Map<number, number[]> {
  const out = new Map<number, number[]>();

  for (const family of families) {
    for (const a of family.spouses) {
      for (const b of family.spouses) {
        if (a !== b) out.set(a, [...(out.get(a) ?? []), b]);
      }
    }
  }

  return new Map([...out].map(([id, ids]) => [id, [...new Set(ids)]]));
}

/**
 * Give every person an x and a y.
 *
 * The rule that makes a family tree readable is simple: a child sits under
 * the middle of its parents. So positions are not negotiated by pulling
 * everybody towards an average, which converges slowly and leaves children
 * visibly off centre. Instead each generation is placed from the one above
 * it, oldest first, and only the people nothing constrains from above are
 * afterwards pulled towards their children.
 */
function assignCoordinates(
  people: IGenealogyPerson[],
  families: IGenealogyFamily[],
  gen: Map<number, number>,
  order: Map<number, number[]>,
): LayoutNode[] {
  const x = new Map<number, number>();

  const partnerOf = new Map<number, Set<number>>();
  for (const family of families) {
    for (const a of family.spouses) {
      for (const b of family.spouses) {
        if (a !== b) {
          if (!partnerOf.has(a)) partnerOf.set(a, new Set());
          partnerOf.get(a)!.add(b);
        }
      }
    }
  }

  const parentsOf = buildParents(families);
  const childrenOf = buildChildren(families);
  const generations = [...order.keys()].sort((a, b) => a - b);

  const pitch = (left: number, right: number) =>
    CARD_WIDTH + (partnerOf.get(left)?.has(right) ? GAP_X : GAP_GROUP);

  // Start from an even row, which is already the final answer for the oldest
  // generation and a sane starting point for the rest.
  for (const g of generations) {
    let cursor = 0;
    let previous: number | null = null;

    for (const id of order.get(g)!) {
      if (previous !== null) cursor += pitch(previous, id);
      x.set(id, cursor);
      previous = id;
    }
  }

  const mean = (ids: number[]): number | null => {
    const values = ids.map((id) => x.get(id)).filter((v): v is number => v !== undefined);
    return values.length ? values.reduce((a, b) => a + b, 0) / values.length : null;
  };

  /** Runs of people in a row that form one couple, in drawing order. */
  const unitsOf = (ids: number[]): number[][] => {
    const units: number[][] = [];

    for (let i = 0; i < ids.length; ) {
      let end = i + 1;
      while (end < ids.length && partnerOf.get(ids[end - 1])?.has(ids[end])) end++;
      units.push(ids.slice(i, end));
      i = end;
    }

    return units;
  };

  // Every couple, and which unit each person belongs to
  const units: number[][] = [];
  const unitOf = new Map<number, number>();
  for (const g of generations) {
    for (const unit of unitsOf(order.get(g)!)) {
      const index = units.push(unit) - 1;
      for (const id of unit) unitOf.set(id, index);
    }
  }

  const relatedUnits = (unit: number[], of: Map<number, number[]>): number[] => {
    const out = new Set<number>();

    for (const id of unit) {
      for (const other of of.get(id) ?? []) {
        const index = unitOf.get(other);
        if (index !== undefined && !unit.includes(other)) out.add(index);
      }
    }

    return [...out];
  };

  const width = (unit: number[]) => {
    let w = CARD_WIDTH;
    for (let i = 1; i < unit.length; i++) w += pitch(unit[i - 1], unit[i]);

    return w;
  };

  const centre = (index: number) => {
    const unit = units[index];
    const first = x.get(unit[0]);
    if (first === undefined) return null;

    return first + width(unit) / 2;
  };

  /** Place a run of people centred on a point, keeping their order. */
  const centreOn = (group: number[], target: number) => {
    let cursor = target - width(group) / 2;

    for (let i = 0; i < group.length; i++) {
      if (i > 0) cursor += pitch(group[i - 1], group[i]);
      x.set(group[i], cursor);
    }
  };

  // Lay the ancestry out as bands.
  //
  // A couple sits under the middle of the parents it descends from, and the
  // oldest generation of each branch is handed a band of its own, allocated
  // left to right in the order the walk produced. Because the bands never
  // overlap, both rules can hold at once: partners stay side by side and a
  // couple stays under its parents. Nudging positions towards an average
  // instead can only satisfy one of the two.
  const done = new Set<number>();
  const visiting = new Set<number>();
  let cursor = 0;

  const placeUp = (index: number) => {
    if (done.has(index) || visiting.has(index)) return;
    visiting.add(index);

    const parents = relatedUnits(units[index], parentsOf);
    for (const parent of parents) placeUp(parent);

    const targets = parents
      .filter((parent) => done.has(parent))
      .map(centre)
      .filter((value): value is number => value !== null);

    if (targets.length) {
      centreOn(units[index], targets.reduce((a, b) => a + b, 0) / targets.length);
    } else {
      centreOn(units[index], cursor + width(units[index]) / 2);
      cursor += width(units[index]) + GAP_GROUP;
    }

    visiting.delete(index);
    done.add(index);
  };

  // Start from the youngest, so the anchor's own ancestry is laid out first
  const byGeneration = units
    .map((unit, index) => index)
    .sort((a, b) => (gen.get(units[b][0]) ?? 0) - (gen.get(units[a][0]) ?? 0));

  for (const index of byGeneration) placeUp(index);

  // Rows keep their order and never overlap
  for (const g of generations) separate(order.get(g)!, x, partnerOf);

  const minX = Math.min(...[...x.values()]);
  const minGen = Math.min(...generations);

  return people.map((person) => ({
    id: person.id,
    person,
    gen: (gen.get(person.id) ?? 0) - minGen,
    x: Math.round(x.get(person.id)! - minX),
    y: ((gen.get(person.id) ?? 0) - minGen) * (CARD_HEIGHT + GAP_Y),
  }));
}

/**
 * Push cards apart so none of them overlap, keeping their order.
 *
 * The pass runs left to right and then right to left, so the row keeps its
 * centre of gravity instead of drifting to one side.
 */
function separate(ids: number[], x: Map<number, number>, partnerOf: Map<number, Set<number>>): void {
  const gapAfter = (i: number) => CARD_WIDTH + (partnerOf.get(ids[i])?.has(ids[i + 1]) ? GAP_X : GAP_GROUP);

  for (let i = 1; i < ids.length; i++) {
    const min = x.get(ids[i - 1])! + gapAfter(i - 1);
    if (x.get(ids[i])! < min) x.set(ids[i], min);
  }

  for (let i = ids.length - 2; i >= 0; i--) {
    const max = x.get(ids[i + 1])! - gapAfter(i);
    if (x.get(ids[i])! > max) x.set(ids[i], max);
  }
}

/**
 * Turn the placed cards into the lines between them.
 */
function buildLinks(nodes: LayoutNode[], families: IGenealogyFamily[]): Layout {
  const byId = new Map(nodes.map((n) => [n.id, n]));

  const couples: CoupleLink[] = [];
  const children: ChildLink[] = [];

  for (const family of families) {
    const spouses = family.spouses.map((id) => byId.get(id)).filter((n): n is LayoutNode => !!n);
    const kids = family.children.map((id) => byId.get(id)).filter((n): n is LayoutNode => !!n);

    let joint: { x: number; y: number };

    if (spouses.length >= 2) {
      // The bar runs between the two partners at the middle of their cards
      const sorted = [...spouses].sort((a, b) => a.x - b.x);
      const left = sorted[0];
      const right = sorted[sorted.length - 1];
      const y = left.y + CARD_HEIGHT / 2;

      couples.push({
        familyId: family.id,
        x1: left.x + CARD_WIDTH,
        x2: right.x,
        y,
        joint: { x: (left.x + CARD_WIDTH + right.x) / 2, y },
        divorced: !!family.div_date,
      });

      joint = { x: (left.x + CARD_WIDTH + right.x) / 2, y: left.y + CARD_HEIGHT };
    } else if (spouses.length === 1) {
      // A single parent: the line starts at the bottom of their card
      joint = { x: spouses[0].x + CARD_WIDTH / 2, y: spouses[0].y + CARD_HEIGHT };
    } else {
      continue; // siblings without a known parent need no lines
    }

    if (!kids.length) continue;

    // One shared horizontal bus, so half siblings of two marriages are
    // visibly two groups rather than one crowd.
    const busY = Math.min(...kids.map((k) => k.y)) - GAP_Y / 2;

    for (const kid of kids) {
      const kx = kid.x + CARD_WIDTH / 2;
      children.push({
        familyId: family.id,
        childId: kid.id,
        path: `M ${joint.x} ${joint.y} L ${joint.x} ${busY} L ${kx} ${busY} L ${kx} ${kid.y}`,
      });
    }
  }

  const width = nodes.length ? Math.max(...nodes.map((n) => n.x)) + CARD_WIDTH : 0;
  const height = nodes.length ? Math.max(...nodes.map((n) => n.y)) + CARD_HEIGHT : 0;

  return { nodes, byId, couples, children, width, height };
}

/** Parents of each person, from the families they are a child of. */
function buildParents(families: IGenealogyFamily[]): Map<number, number[]> {
  const out = new Map<number, number[]>();

  for (const family of families) {
    for (const child of family.children) {
      out.set(child, [...(out.get(child) ?? []), ...family.spouses]);
    }
  }

  return out;
}

/** Children of each person, across all their families. */
function buildChildren(families: IGenealogyFamily[]): Map<number, number[]> {
  const out = new Map<number, number[]>();

  for (const family of families) {
    for (const spouse of family.spouses) {
      out.set(spouse, [...(out.get(spouse) ?? []), ...family.children]);
    }
  }

  return out;
}
