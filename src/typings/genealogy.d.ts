declare module '@typings' {
  /** People backend a genealogical person can be mapped to */
  export type IGenealogyBackend = 'xmpfaces' | 'recognize' | 'facerecognition';

  /** An archive folder a tree can live in */
  export type IArchive = {
    /** Nextcloud file id of the folder; this is what permissions hang off */
    folder_id: number;
    /** Folder name, e.g. "Familie - mütterlicherseits" */
    name: string;
    /** Path relative to the user folder */
    path: string;
    /** Whether the user may write in this archive */
    writable: boolean;
  };

  /** One family tree */
  export type ITree = {
    id: number;
    /** Display name, e.g. "Stammbaum mütterlicherseits" */
    name: string;
    /** File id of the archive folder the tree belongs to */
    folder_id: number;
    folder_path: string;
    /** Name of that archive folder */
    archive: string;
    /** Whether the current user may import into and change this tree */
    writable: boolean;
    created_at: number;
    updated_at: number;
    /** Most recent applied import, if any */
    last_import?: IGenealogyImport | null;
  };

  /** The connection between a genealogical person and a Memories person */
  export type IPersonMapping = {
    backend: IGenealogyBackend;
    cluster_id: string;
    cluster_name: string;
    /** 'manual' when a person chose it, 'auto' for an unambiguous exact match */
    source: string;
  };

  /** A dated and placed event of a person */
  export type IGenealogyEvent = {
    /** Date exactly as the GEDCOM wrote it, e.g. "ABT 1931" */
    date: string;
    /** Parsed year, if there is one */
    y: number | null;
    place: string;
  };

  /** A person in a family tree */
  export type IGenealogyPerson = {
    /** Permanent internal id; survives every GEDCOM update */
    id: number;
    tree_id: number;
    /** Cross reference of the last import, e.g. "I123". Not an identity. */
    xref: string;
    /** False when the last import no longer contained this person */
    active: boolean;
    given: string;
    surname: string;
    /** Full name for display */
    name: string;
    sex: string;
    birth: IGenealogyEvent;
    death: IGenealogyEvent;
    /** Everything else the GEDCOM carried */
    data: Record<string, any>;
    /** The Memories person this is connected to, if any */
    mapping: IPersonMapping | null;
    /** Part of a hidden branch; only admins ever get such people */
    hidden?: boolean;
    /** Hidden by an admin directly, which also hides their branch */
    hidden_anchor?: boolean;
  };

  /** A partnership and its children */
  export type IGenealogyFamily = {
    id: number;
    marr_date: string;
    marr_place: string;
    div_date: string;
    /** Person ids of the partners */
    spouses: number[];
    /** Person ids of the children, in the order the file listed them */
    children: number[];
  };

  /** The people and families to draw */
  export type IGenealogyGraph = {
    tree: ITree;
    people: IGenealogyPerson[];
    families: IGenealogyFamily[];
    /** True when the tree was too large to send in one piece */
    truncated: boolean;
    /** Whether the user may hide branches (Nextcloud admins) */
    can_hide?: boolean;
  };

  /** A Memories person that can be mapped to */
  export type IMemoriesPerson = {
    backend: IGenealogyBackend;
    id: number | string;
    name: string;
    /** Number of photos in this cluster */
    count: number;
  };

  /** A proposed mapping, with how much it can be trusted */
  export type IMappingSuggestion = IMemoriesPerson & {
    score: number;
    confidence: 'high' | 'medium' | 'low';
  };

  /** One entry of the import history */
  export type IGenealogyImport = {
    id: number;
    tree_id: number;
    filename: string;
    checksum: string;
    filesize: number;
    status: 'preview' | 'applied' | 'cancelled' | 'failed';
    person_count: number;
    family_count: number;
    added_count: number;
    changed_count: number;
    removed_count: number;
    restored_count: number;
    conflicts_count: number;
    report: {
      header?: Record<string, string>;
      warnings?: string[];
    };
    uid: string;
    imported_at: number;
  };

  /** What an import would change, shown before it is applied */
  export type IImportPreview = {
    import_id: number;
    tree: ITree;
    filename: string;
    header: Record<string, string>;
    warnings: string[];
    person_count: number;
    family_count: number;
    summary: {
      added: number;
      changed: number;
      unchanged: number;
      removed: number;
      restored: number;
      conflicts: number;
    };
    preview: {
      added: { name: string; life: string }[];
      changed: { id: number; was: string; now: string; fields: string[] }[];
      removed: { id: number; name: string; life: string; mapped: boolean }[];
      conflicts: IGenealogyConflict[];
    };
  };

  /** Something the import refused to decide on its own */
  export type IGenealogyConflict = {
    id?: number;
    kind: 'ambiguous_match' | 'mapping_review' | 'removed_mapped' | 'duplicate_identifier';
    xref: string | null;
    person_id: number | null;
    candidates: { id: number; score: number; name: string }[];
    detail: Record<string, any>;
    status?: string;
    created_at?: number;
  };
}
