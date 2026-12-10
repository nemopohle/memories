import type { IGenealogyFamily, IGenealogyPerson } from '@typings';

/**
 * Layout of a family tree around one person.
 *
 * The tree is drawn the way genealogy programs show it, not as a whole
 * graph: the person in focus in the middle, their direct ancestors above as
 * couples, their siblings and half siblings beside them, and children below.
 * Everybody else is a click away. Drawing everyone at once forces every
 * partner of every person into one row, and the lines to the children of
 * different marriages run into each other; that is what made the old view
 * unreadable.
 *
 * Three rules keep it legible:
 *
 * 1. Only one partner sits next to a person. Further partners are a badge on
 *    the card, and the reader can switch which one is shown.
 * 2. Lines to children start at the couple they descend from, or at the one
 *    parent drawn, and every family has its own line. Half siblings are never
 *    hung from one shared bar.
 * 3. Groups are labelled relative to the person in focus ("Parents of Nemo").
 *
 * Nothing here touches the DOM, so the geometry can be tested on its own.
 */

/** Size of a person card, in pixels. */
export const CARD_WIDTH = 168;
export const CARD_HEIGHT = 104;

/** Horizontal gap between two partners or two siblings. */
const GAP_X = 26;

/** Extra gap between two groups (other parents, other families). */
const GAP_GROUP = 56;

/** Vertical distance between the bottom of one row and the top of the next. */
const GAP_Y = 120;

/** Generations of ancestors drawn without expanding anything. */
const ANCESTOR_DEPTH = 3;

export type LayoutNode = {
  id: number;
  person: IGenealogyPerson;
  /** Row, 0 is the topmost one drawn */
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
  /** Drawn dashed when the partnership ended */
  divorced: boolean;
};

/** A line from a couple or a single parent down to one child. */
export type ChildLink = {
  familyId: number;
  childId: number;
  path: string;
};

/** A group label such as "Siblings of Nemo". */
export type GroupLabel = {
  key: string;
  kind: LabelKind;
  /** Family whose line the label sits on */
  familyId: number;
  /** Given name of the person in focus */
  name: string;
  /** Other parent, for children of a partner not drawn */
  partner?: string;
  /** Generations above the focus, for ancestors */
  level?: number;
  /** Centre of the label */
  x: number;
  y: number;
};

export type LabelKind = 'ancestors' | 'siblings' | 'half-siblings' | 'children' | 'children-with' | 'nephews';

/** An arrow on a card that shows more of the tree. */
export type Expander = {
  id: number;
  dir: 'up' | 'down';
  /** Expanding happens in place; otherwise the arrow moves the focus */
  inPlace: boolean;
  x: number;
  y: number;
};

/** The number of further partners of a person, shown on their card. */
export type PartnerBadge = {
  id: number;
  count: number;
  /** Switching happens in place; otherwise the badge moves the focus */
  inPlace: boolean;
  x: number;
  y: number;
};

export type Layout = {
  nodes: LayoutNode[];
  byId: Map<number, LayoutNode>;
  couples: CoupleLink[];
  children: ChildLink[];
  labels: GroupLabel[];
  expanders: Expander[];
  badges: PartnerBadge[];
  width: number;
  height: number;
};

/** What the reader opened or switched, kept by the view. */
export type LayoutState = {
  /** Ancestors whose parents are drawn beyond the default depth */
  expandedUp?: Set<number>;
  /** People whose children are drawn although they normally are not */
  expandedDown?: Set<number>;
  /** Family whose partner is shown next to a person */
  partnerFamily?: Map<number, number>;
};

/**
 * Lay out the tree around a person.
 *
 * @param focus Person in the middle; falls back to {@link defaultFocus}
 */
export function layout(
  people: IGenealogyPerson[],
  families: IGenealogyFamily[],
  focus?: number | null,
  state: LayoutState = {},
): Layout {
  const graph = new Graph(people, families);
  const root = focus && graph.person.has(focus) ? focus : defaultFocus(people, families);

  if (root === null) {
    return {
      nodes: [],
      byId: new Map(),
      couples: [],
      children: [],
      labels: [],
      expanders: [],
      badges: [],
      width: 0,
      height: 0,
    };
  }

  return new Builder(graph, root, state).build();
}

/**
 * The person to centre on when nobody was chosen.
 *
 * Ancestry and most other programs write the home person of a tree first,
 * and people get their ids in file order on the first import, so the
 * lowest id is the person the tree was researched for.
 */
export function defaultFocus(people: IGenealogyPerson[], families: IGenealogyFamily[]): number | null {
  void families;
  if (!people.length) return null;

  return Math.min(...people.map((p) => p.id));
}

// ------------------------------------------------------------------ graph

/** Families and people indexed for the walks below. */
class Graph {
  readonly person: Map<number, IGenealogyPerson>;
  readonly families: IGenealogyFamily[];
  private readonly asChild = new Map<number, IGenealogyFamily[]>();
  private readonly asSpouse = new Map<number, IGenealogyFamily[]>();

  constructor(people: IGenealogyPerson[], families: IGenealogyFamily[]) {
    this.person = new Map(people.map((p) => [p.id, p]));

    // Only the parts of a family whose people we actually have
    this.families = families
      .map((f) => ({
        ...f,
        spouses: f.spouses.filter((id) => this.person.has(id)),
        children: f.children.filter((id) => this.person.has(id)),
      }))
      .filter((f) => f.spouses.length + f.children.length > 0);

    for (const family of this.families) {
      for (const id of family.children) push(this.asChild, id, family);
      for (const id of family.spouses) push(this.asSpouse, id, family);
    }
  }

  /** The family a person was born into; the one with both parents first. */
  birthFamily(id: number): IGenealogyFamily | null {
    const families = this.asChild.get(id) ?? [];
    return families.find((f) => f.spouses.length > 1) ?? families.find((f) => f.spouses.length) ?? null;
  }

  /** Families in which a person is a partner, in file order. */
  spouseFamilies(id: number): IGenealogyFamily[] {
    return this.asSpouse.get(id) ?? [];
  }

  /** The other partner of a family, if there is one. */
  partnerIn(family: IGenealogyFamily, id: number): number | null {
    return family.spouses.find((s) => s !== id) ?? null;
  }

  /** Number of different partners of a person. */
  partnerCount(id: number): number {
    const partners = new Set<number>();
    for (const family of this.spouseFamilies(id)) {
      const partner = this.partnerIn(family, id);
      if (partner !== null) partners.add(partner);
    }
    return partners.size;
  }

  parentsOf(id: number): number[] {
    return (this.asChild.get(id) ?? []).flatMap((f) => f.spouses);
  }

  childrenOf(id: number): number[] {
    return this.spouseFamilies(id).flatMap((f) => f.children);
  }
}

function push<K, V>(map: Map<K, V[]>, key: K, value: V) {
  const list = map.get(key);
  if (list) list.push(value);
  else map.set(key, [value]);
}

// ---------------------------------------------------------------- builder

/** A person drawn with the partner beside them, and their children below. */
type Unit = {
  id: number;
  /** Partner drawn beside the person, and the family they form */
  partner: number | null;
  family: IGenealogyFamily | null;
  gen: number;
  /** Children per family, other families first, the drawn couple last */
  groups: { family: IGenealogyFamily; kids: Unit[] }[];
  width: number;
  /** Left edge of the person's card */
  x: number;
};

/** A couple of ancestors (or a single known parent) above a child. */
type AncestorUnit = {
  ids: number[];
  family: IGenealogyFamily;
  /** The child on the line to the focus */
  child: number;
  level: number;
  x: number;
  desired: number;
};

/** The row of the person in focus, and the groups it falls into. */
type Row = {
  units: Unit[];
  groups: { kind: LabelKind; familyId: number; from: number; to: number }[];
};

class Builder {
  private readonly placed = new Set<number>();
  private readonly nodes = new Map<number, { gen: number; x: number }>();
  private readonly couples: CoupleLink[] = [];
  private readonly links: ChildLink[] = [];
  private readonly labels: GroupLabel[] = [];
  /** People on the direct line above the focus */
  private readonly ancestors = new Set<number>();
  /** People whose children are drawn */
  private readonly withChildren = new Set<number>();
  /** People whose parents are drawn */
  private readonly withParents = new Set<number>();
  /** Partner shown next to each person who has one drawn */
  private readonly shownPartner = new Map<number, number>();
  /** People drawn as a unit of their own, whose children and partner can be switched here */
  private readonly unitIds = new Set<number>();
  private readonly name: string;

  constructor(
    private readonly g: Graph,
    private readonly focus: number,
    private readonly state: LayoutState,
  ) {
    const person = g.person.get(focus)!;
    this.name = (person.given || person.name).split(' ')[0];
  }

  build(): Layout {
    const row = this.focusRow();
    this.placeRow(row);
    this.ancestry(row);

    return this.finish();
  }

  // -------------------------------------------------------------- rows

  /**
   * The row of the focus: half siblings on the father's side, the siblings
   * with the focus among them, then half siblings on the mother's side.
   */
  private focusRow(): Row {
    const birth = this.g.birthFamily(this.focus);
    const [father, mother] = birth?.spouses ?? [];

    const units: Unit[] = [];
    const groups: Row['groups'] = [];

    const addGroup = (family: IGenealogyFamily, ids: number[], kind: LabelKind, depth: (id: number) => number) => {
      const fresh = ids.filter((id) => !this.placed.has(id));
      if (!fresh.length) return;

      const from = units.length;
      for (const id of fresh) {
        if (this.placed.has(id)) continue; // a partner drawn earlier in the row
        units.push(this.unit(id, 0, depth(id)));
      }
      groups.push({ kind, familyId: family.id, from, to: units.length - 1 });
    };

    // Reserve the parents, so a half sibling's family does not draw them
    if (father !== undefined) this.placed.add(father);
    if (mother !== undefined) this.placed.add(mother);

    const half = (parent: number | undefined) =>
      parent === undefined
        ? []
        : this.g
            .spouseFamilies(parent)
            .filter((f) => f !== birth)
            .map((f) => [f, f.children.filter((c) => c !== this.focus)] as const);

    // The focus first, so their partner is the one beside them
    const siblings = birth
      ? sortByBirth(birth.children.map((id) => this.g.person.get(id)!)).map((p) => p.id)
      : [this.focus];
    const focusUnit = this.unit(this.focus, 0, 1);
    const kidDepth = (): number => 1;

    for (const [f, ids] of half(father)) addGroup(f, ids, 'half-siblings', kidDepth);

    const from = units.length;
    for (const id of siblings) {
      if (id === this.focus) units.push(focusUnit);
      else if (!this.placed.has(id)) units.push(this.unit(id, 0, kidDepth()));
    }
    groups.push({ kind: 'siblings', familyId: birth?.id ?? 0, from, to: units.length - 1 });

    for (const [f, ids] of half(mother)) addGroup(f, ids, 'half-siblings', kidDepth);

    if (father !== undefined) this.placed.delete(father);
    if (mother !== undefined) this.placed.delete(mother);

    return { units, groups };
  }

  /**
   * A person, the partner shown beside them, and their children.
   *
   * @param depth Generations of descendants to draw below them
   */
  private unit(id: number, gen: number, depth: number): Unit {
    this.placed.add(id);
    this.unitIds.add(id);

    const families = this.g.spouseFamilies(id);
    const family = this.chosenFamily(id, families);
    let partner = family ? this.g.partnerIn(family, id) : null;

    if (partner !== null && this.placed.has(partner)) partner = null;
    if (partner !== null) {
      this.placed.add(partner);
      this.shownPartner.set(id, partner);
      this.shownPartner.set(partner, id);
    }

    const unit: Unit = { id, partner, family: partner !== null ? family : null, gen, groups: [], width: 0, x: 0 };

    if (depth > 0 || this.state.expandedDown?.has(id)) {
      // Children of other partners hang from the person's own card, on the
      // far side from the partner; the drawn couple's children come last.
      const ordered = [...families.filter((f) => f !== unit.family), ...(unit.family ? [unit.family] : [])];

      for (const f of ordered) {
        const kids = sortByBirth(f.children.filter((c) => !this.placed.has(c)).map((c) => this.g.person.get(c)!));
        if (!kids.length) continue;

        unit.groups.push({ family: f, kids: kids.map((k) => this.unit(k.id, gen + 1, depth - 1)) });
      }

      if (unit.groups.length) this.withChildren.add(id);
    }

    unit.width = Math.max(unitWidth(unit), childrenWidth(unit));
    return unit;
  }

  /** The family whose partner is drawn next to a person. */
  private chosenFamily(id: number, families: IGenealogyFamily[]): IGenealogyFamily | null {
    const withPartner = families.filter((f) => f.spouses.length > 1);
    const chosen = this.state.partnerFamily?.get(id);

    return withPartner.find((f) => f.id === chosen) ?? withPartner[0] ?? null;
  }

  // ---------------------------------------------------------- placement

  private placeRow(row: Row) {
    let cursor = 0;
    let group = 0;

    row.units.forEach((unit, index) => {
      if (index > 0) {
        const nextGroup = row.groups.findIndex((g) => index >= g.from && index <= g.to);
        cursor += nextGroup !== group ? GAP_GROUP : GAP_X;
        group = nextGroup;
      }
      this.placeUnit(unit, cursor);
      cursor += unit.width;
    });

    // Labels for the groups of the focus row
    for (const g of row.groups) {
      const members = row.units.slice(g.from, g.to + 1);
      if (!members.length) continue;
      // The parents' label sits on that line already
      if (g.kind === 'siblings') continue;

      const left = Math.min(...members.map((u) => u.x));
      const right = Math.max(...members.map((u) => u.x + unitWidth(u)));
      this.labels.push({
        key: `row-${g.from}`,
        kind: g.kind,
        familyId: g.familyId,
        name: this.name,
        x: (left + right) / 2,
        y: labelAbove(0),
      });
    }

    // Children of the focus and of the siblings
    for (const unit of row.units) {
      for (const group of unit.groups) {
        const left = Math.min(...group.kids.map((k) => k.x));
        const right = Math.max(...group.kids.map((k) => k.x + unitWidth(k)));
        const isFocus = unit.id === this.focus;
        const partnerId = this.g.partnerIn(group.family, unit.id);
        const drawnTogether = unit.family === group.family;

        this.labels.push({
          key: `kids-${group.family.id}`,
          familyId: group.family.id,
          kind: !isFocus ? 'nephews' : drawnTogether || partnerId === null ? 'children' : 'children-with',
          name: this.name,
          partner: partnerId !== null ? this.g.person.get(partnerId)?.name : undefined,
          x: (left + right) / 2,
          y: labelAbove(1),
        });
      }
    }
  }

  /** Put a unit and everything below it at a left edge. */
  private placeUnit(unit: Unit, left: number) {
    const own = unitWidth(unit);
    const below = childrenWidth(unit);

    // Children first, then the person centred over them
    let kidsLeft = left + Math.max(0, (own - below) / 2);
    unit.groups.forEach((group, i) => {
      if (i > 0) kidsLeft += GAP_GROUP;
      group.kids.forEach((kid, j) => {
        if (j > 0) kidsLeft += GAP_X;
        this.placeUnit(kid, kidsLeft);
        kidsLeft += kid.width;
      });
    });

    unit.x = below > own ? left + (below - own) / 2 : left;

    // With children of other partners on the left and the drawn couple's
    // children on the right, the couple sits over the border between the
    // two. Centred over all of them, the line from the couple would have to
    // cross the bar to the other families.
    const others = unit.groups.filter((g) => g.family !== unit.family).flatMap((g) => g.kids);
    const together = unit.groups.find((g) => g.family === unit.family)?.kids ?? [];
    if (unit.partner !== null && others.length && together.length) {
      const border = (Math.max(...others.map((k) => k.x + CARD_WIDTH)) + Math.min(...together.map((k) => k.x))) / 2;
      const wanted = border - CARD_WIDTH - GAP_X / 2;
      unit.x = Math.min(Math.max(wanted, left), left + unit.width - own);
    }

    this.nodes.set(unit.id, { gen: unit.gen, x: unit.x });
    if (unit.partner !== null) {
      this.nodes.set(unit.partner, { gen: unit.gen, x: unit.x + CARD_WIDTH + GAP_X });
    }
  }

  // ----------------------------------------------------------- ancestry

  /**
   * The direct ancestors of the focus, as couples above the row.
   *
   * Each couple is centred over the child it leads to, then the row is
   * pushed apart where couples would overlap.
   */
  private ancestry(row: Row) {
    const birth = this.g.birthFamily(this.focus);
    if (!birth) return;

    // The parents sit over the middle of their children
    const siblingGroup = row.groups.find((g) => g.kind === 'siblings')!;
    const siblings = row.units.slice(siblingGroup.from, siblingGroup.to + 1);
    const centre = (Math.min(...siblings.map((u) => u.x)) + Math.max(...siblings.map((u) => u.x)) + CARD_WIDTH) / 2;

    let level = 1;
    let current: AncestorUnit[] = [this.ancestorUnit(birth, this.focus, level, centre)].filter(
      (u): u is AncestorUnit => !!u,
    );

    while (current.length) {
      this.settle(current);

      for (const unit of current) {
        unit.ids.forEach((id, i) => {
          this.nodes.set(id, { gen: -level, x: unit.x + i * (CARD_WIDTH + GAP_X) });
          this.ancestors.add(id);
        });
        this.withParents.add(unit.child);

        this.labels.push({
          key: `anc-${unit.family.id}`,
          kind: 'ancestors',
          familyId: unit.family.id,
          name: this.name,
          level,
          x: unit.x + coupleWidth(unit.ids.length) / 2,
          y: labelBelow(-level),
        });
      }

      // The parents of every ancestor drawn, left to right
      level++;
      const next: AncestorUnit[] = [];
      for (const unit of current) {
        for (const id of unit.ids) {
          const deep = level > ANCESTOR_DEPTH && !this.state.expandedUp?.has(id);
          if (deep) continue;

          const family = this.g.birthFamily(id);
          if (!family) continue;

          const x = this.nodes.get(id)!.x + CARD_WIDTH / 2;
          const parents = this.ancestorUnit(family, id, level, x);
          if (parents) next.push(parents);
        }
      }
      current = next;
    }
  }

  private ancestorUnit(family: IGenealogyFamily, child: number, level: number, centre: number): AncestorUnit | null {
    const ids = family.spouses.filter((id) => !this.placed.has(id));
    if (!ids.length) return null;

    for (const id of ids) this.placed.add(id);
    if (ids.length > 1) {
      this.shownPartner.set(ids[0], ids[1]);
      this.shownPartner.set(ids[1], ids[0]);
    }

    const width = coupleWidth(ids.length);
    return { ids, family, child, level, x: centre - width / 2, desired: centre - width / 2 };
  }

  /** Push the couples of one row apart, keeping their order and centre. */
  private settle(units: AncestorUnit[]) {
    for (let i = 1; i < units.length; i++) {
      const min = units[i - 1].x + coupleWidth(units[i - 1].ids.length) + GAP_GROUP;
      if (units[i].x < min) units[i].x = min;
    }

    // Keep the row balanced around where it wanted to be
    const drift = units.reduce((sum, u) => sum + (u.x - u.desired), 0) / units.length;
    for (const unit of units) unit.x -= drift;
  }

  // -------------------------------------------------------------- finish

  private finish(): Layout {
    const minGen = Math.min(...[...this.nodes.values()].map((n) => n.gen));
    const minX = Math.min(...[...this.nodes.values()].map((n) => n.x), ...this.labels.map((l) => l.x - 90));
    const pad = 20;

    const yOf = (gen: number) => (gen - minGen) * (CARD_HEIGHT + GAP_Y) + pad;
    const xOf = (x: number) => Math.round(x - minX + pad);

    const nodes: LayoutNode[] = [...this.nodes].map(([id, n]) => ({
      id,
      person: this.g.person.get(id)!,
      gen: n.gen - minGen,
      x: xOf(n.x),
      y: yOf(n.gen),
    }));
    const byId = new Map(nodes.map((n) => [n.id, n]));

    const labels = this.labels.map((l) => ({ ...l, x: xOf(l.x), y: l.y - minGen * (CARD_HEIGHT + GAP_Y) + pad }));
    this.buildLines(byId, labels);

    const expanders: Expander[] = [];
    const badges: PartnerBadge[] = [];

    for (const node of nodes) {
      const id = node.id;
      const isAncestor = this.ancestors.has(id);

      // More ancestors above somebody whose parents are not drawn
      if (!this.withParents.has(id) && this.g.birthFamily(id)) {
        const parents = this.g.birthFamily(id)!.spouses;
        if (!parents.some((p) => byId.has(p))) {
          expanders.push({ id, dir: 'up', inPlace: isAncestor, x: node.x + CARD_WIDTH / 2, y: node.y });
        }
      }

      // Children not drawn
      const kids = this.g.childrenOf(id);
      if (kids.some((k) => !byId.has(k))) {
        expanders.push({
          id,
          dir: 'down',
          inPlace: this.unitIds.has(id),
          x: node.x + CARD_WIDTH / 2,
          y: node.y + CARD_HEIGHT,
        });
      }

      // Partners beyond the one drawn
      const shown = this.shownPartner.has(id) ? 1 : 0;
      const more = this.g.partnerCount(id) - shown;
      if (more > 0) {
        badges.push({ id, count: more, inPlace: this.unitIds.has(id), x: node.x + CARD_WIDTH, y: node.y });
      }
    }

    const width = nodes.length
      ? Math.max(...nodes.map((n) => n.x + CARD_WIDTH), ...labels.map((l) => l.x + 90)) + pad
      : 0;
    const height = nodes.length ? Math.max(...nodes.map((n) => n.y)) + CARD_HEIGHT + pad + 12 : 0;

    return { nodes, byId, couples: this.couples, children: this.links, labels, expanders, badges, width, height };
  }

  /** Partner bars, and the lines from each family down to its children. */
  private buildLines(byId: Map<number, LayoutNode>, labels: GroupLabel[]) {
    const drawnCouple = new Map<number, IGenealogyFamily>();

    for (const family of this.g.families) {
      const spouses = family.spouses.map((id) => byId.get(id)).filter((n): n is LayoutNode => !!n);
      if (spouses.length < 2) continue;

      const [a, b] = spouses;
      const adjacent = this.shownPartner.get(a.id) === b.id || this.shownPartner.get(b.id) === a.id;
      if (!adjacent || a.y !== b.y) continue;

      const left = a.x < b.x ? a : b;
      const right = a.x < b.x ? b : a;
      this.couples.push({
        familyId: family.id,
        x1: left.x + CARD_WIDTH,
        x2: right.x,
        y: left.y + CARD_HEIGHT / 2,
        divorced: !!family.div_date,
      });
      drawnCouple.set(family.id, family);
    }

    // Every family with children drawn hangs from a stem of its own. The
    // stems of one parent's families meet on a short bar just below that
    // parent, so a father of three marriages has one line down, a bar, and
    // three stems, each with its own bracket over its own children. Bars of
    // different parents that would overlap get different heights.
    type Stem = { familyId: number; kids: LayoutNode[]; centre: number };
    type Bus = { key: string; x: number; y: number; bottom: number; row: number; stems: Stem[]; level: number };

    const buses = new Map<string, Bus>();

    for (const family of this.g.families) {
      const kids = family.children.map((id) => byId.get(id)).filter((n): n is LayoutNode => !!n);
      const parents = family.spouses.map((id) => byId.get(id)).filter((n): n is LayoutNode => !!n);
      if (!kids.length || !parents.length) continue;

      // Only children drawn on the next row below these parents
      const parentRow = Math.max(...parents.map((p) => p.gen));
      const row = kids.filter((k) => k.gen === parentRow + 1).sort((a, b) => a.x - b.x);
      if (!row.length) continue;

      let bus: Bus;
      if (drawnCouple.has(family.id)) {
        // From the middle of the bar between the two partners
        const xs = parents.map((p) => p.x);
        const x = (Math.min(...xs) + Math.max(...xs) + CARD_WIDTH) / 2;
        bus = {
          key: `f${family.id}`,
          x,
          y: parents[0].y + CARD_HEIGHT / 2,
          bottom: parents[0].y + CARD_HEIGHT,
          row: parentRow,
          stems: [],
          level: 0,
        };
      } else {
        // From the bottom of the one parent drawn here
        const parent = parents.find((p) => this.withChildren.has(p.id)) ?? parents[0];
        const key = `p${parent.id}`;
        bus = buses.get(key) ?? {
          key,
          x: parent.x + CARD_WIDTH / 2,
          y: parent.y + CARD_HEIGHT,
          bottom: parent.y + CARD_HEIGHT,
          row: parentRow,
          stems: [],
          level: 0,
        };
      }

      const centre = (row[0].x + row[row.length - 1].x + CARD_WIDTH) / 2;
      bus.stems.push({ familyId: family.id, kids: row, centre });
      buses.set(bus.key, bus);
    }

    // Heights of the bars: overlapping ones of one row go one below another
    const span = (bus: Bus): [number, number] => {
      const xs = [bus.x, ...bus.stems.map((s) => s.centre)];
      return [Math.min(...xs), Math.max(...xs)];
    };
    const byRow = new Map<number, Bus[]>();
    for (const bus of buses.values()) push(byRow, bus.row, bus);

    for (const list of byRow.values()) {
      const ends: number[] = [];
      for (const bus of list.sort((a, b) => span(a)[0] - span(b)[0])) {
        const [left, right] = span(bus);
        if (right - left < 1) continue; // a straight line needs no bar

        let level = ends.findIndex((end) => end + 16 < left);
        if (level < 0) level = ends.length;
        ends[level] = right;
        bus.level = level;
      }
    }

    const labelOf = new Map<number, GroupLabel[]>();
    for (const label of labels) push(labelOf, label.familyId, label);

    for (const bus of buses.values()) {
      const kidTop = Math.min(...bus.stems.flatMap((s) => s.kids.map((k) => k.y)));
      const barY = bus.bottom + 18 + bus.level * 12;
      const bracketY = kidTop - 24;
      const [left, right] = span(bus);

      let path = `M ${bus.x} ${bus.y} V ${barY}`;
      if (right - left >= 1) path += ` M ${left} ${barY} H ${right}`;

      for (const stem of bus.stems) {
        path += ` M ${stem.centre} ${barY} V ${bracketY}`;

        const first = stem.kids[0].x + CARD_WIDTH / 2;
        const last = stem.kids[stem.kids.length - 1].x + CARD_WIDTH / 2;
        if (last - first >= 1) path += ` M ${first} ${bracketY} H ${last}`;

        for (const kid of stem.kids) {
          const kx = kid.x + CARD_WIDTH / 2;
          path += ` M ${kx} ${bracketY} V ${kid.y}`;
        }

        // The family's label sits on its stem
        for (const label of labelOf.get(stem.familyId) ?? []) {
          label.x = stem.centre;
          label.y = (barY + bracketY) / 2 + 2;
        }
      }

      this.links.push({ familyId: bus.stems[0].familyId, childId: 0, path });
    }
  }
}

// ---------------------------------------------------------------- helpers

function unitWidth(unit: Unit): number {
  return coupleWidth(unit.partner !== null ? 2 : 1);
}

function coupleWidth(count: number): number {
  return count > 1 ? 2 * CARD_WIDTH + GAP_X : CARD_WIDTH;
}

function childrenWidth(unit: Unit): number {
  let width = 0;
  unit.groups.forEach((group, i) => {
    if (i > 0) width += GAP_GROUP;
    group.kids.forEach((kid, j) => {
      if (j > 0) width += GAP_X;
      width += kid.width;
    });
  });
  return width;
}

/** Labels of a row's groups sit in the gap above it. */
function labelAbove(gen: number): number {
  return gen * (CARD_HEIGHT + GAP_Y) - 22;
}

/** Labels of ancestor couples sit just below them. */
function labelBelow(gen: number): number {
  return gen * (CARD_HEIGHT + GAP_Y) + CARD_HEIGHT + 20;
}

/** Oldest first; people without a year keep their place at the end. */
function sortByBirth(people: IGenealogyPerson[]): IGenealogyPerson[] {
  return people
    .map((p, i) => ({ p, i }))
    .sort((a, b) => (a.p.birth.y ?? 9999) - (b.p.birth.y ?? 9999) || a.i - b.i)
    .map(({ p }) => p);
}
