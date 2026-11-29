import { translate as t } from '@services/l10n';

import ImageMultiple from 'vue-material-design-icons/ImageMultiple.vue';
import VideoIcon from 'vue-material-design-icons/PlayCircle.vue';
import FolderIcon from 'vue-material-design-icons/Folder.vue';
import DocumentIcon from 'vue-material-design-icons/FileDocumentMultipleOutline.vue';
import FamilyTreeIcon from 'vue-material-design-icons/FamilyTree.vue';
import Star from 'vue-material-design-icons/Star.vue';
import AlbumIcon from 'vue-material-design-icons/ImageAlbum.vue';
import ArchiveIcon from 'vue-material-design-icons/PackageDown.vue';
import CalendarIcon from 'vue-material-design-icons/Calendar.vue';
import PeopleIcon from 'vue-material-design-icons/AccountBoxMultiple.vue';
import MarkerIcon from 'vue-material-design-icons/MapMarker.vue';
import TagsIcon from 'vue-material-design-icons/Tag.vue';
import MapIcon from 'vue-material-design-icons/Map.vue';
import SearchIcon from 'vue-material-design-icons/Magnify.vue';

import type { IConfig } from '@typings';

export type NavItem = {
  /** Name of the route this item links to (see router.ts) */
  name: string;
  /** Human readable (translated) label */
  title: string;
  /** Icon component rendered through <component :is> */
  icon: any;
  /** Item is only shown if this is truthy (always shown when undefined) */
  if?: any;
};

/**
 * Route names that are excluded from the main navigation.
 *
 * The routes themselves stay registered, so deep links and any
 * in-app links to them keep working; they are only hidden from
 * the navigation sidebar.
 */
export const NAV_HIDDEN: readonly string[] = ['explore', 'archive', 'thisday'];

/** Label for the Recognize people backend, or false if unavailable. */
function recognizeTitle(config: IConfig): string | false {
  if (!config.recognize_enabled) {
    return false;
  }

  if (config.facerecognition_installed) {
    return t('memories', 'People (Recognize)');
  }

  return t('memories', 'People');
}

/** Label for the Face Recognition people backend, or false if unavailable. */
function faceRecognitionTitle(config: IConfig): string | false {
  if (!config.facerecognition_installed) {
    return false;
  }

  if (config.recognize_enabled) {
    return t('memories', 'People (Face Recognition)');
  }

  return t('memories', 'People');
}

/** Label for the XMP metadata people backend, or false if unavailable. */
function xmpFacesTitle(config: IConfig): string | false {
  if (!config.xmpfaces_enabled) {
    return false;
  }

  if (config.recognize_enabled || config.facerecognition_installed) {
    return t('memories', 'People (Metadata)');
  }

  return t('memories', 'People');
}

/**
 * Full, ordered definition of every main navigation entry.
 *
 * This is the single place where navigation items are declared;
 * use `getNavItems` to get the list that should actually be rendered.
 */
export function navDefinition(config: IConfig): NavItem[] {
  const recognize = recognizeTitle(config);
  const facerecognition = faceRecognitionTitle(config);
  const xmpfaces = xmpFacesTitle(config);

  return [
    {
      name: 'timeline',
      icon: ImageMultiple,
      title: t('memories', 'Timeline'),
    },
    {
      name: 'videos',
      icon: VideoIcon,
      title: t('memories', 'Videos'),
    },
    {
      name: 'documents',
      icon: DocumentIcon,
      title: t('memories', 'Documents'),
    },
    {
      name: 'genealogy',
      icon: FamilyTreeIcon,
      title: t('memories', 'Family tree'),
      if: config.genealogy_enabled,
    },
    {
      name: 'explore',
      icon: SearchIcon,
      title: t('memories', 'Explore'),
    },
    {
      name: 'folders',
      icon: FolderIcon,
      title: t('memories', 'Folders'),
    },
    {
      name: 'favorites',
      icon: Star,
      title: t('memories', 'Favorites'),
    },
    {
      name: 'albums',
      icon: AlbumIcon,
      title: t('memories', 'Albums'),
      if: config.albums_enabled,
    },
    {
      name: 'recognize',
      icon: PeopleIcon,
      title: recognize || '',
      if: recognize,
    },
    {
      name: 'facerecognition',
      icon: PeopleIcon,
      title: facerecognition || '',
      if: facerecognition,
    },
    {
      name: 'xmpfaces',
      icon: PeopleIcon,
      title: xmpfaces || '',
      if: xmpfaces,
    },
    {
      name: 'archive',
      icon: ArchiveIcon,
      title: t('memories', 'Archive'),
    },
    {
      name: 'thisday',
      icon: CalendarIcon,
      title: t('memories', 'On this day'),
    },
    {
      name: 'places',
      icon: MarkerIcon,
      title: t('memories', 'Places'),
      if: config.places_gis > 0,
    },
    {
      name: 'map',
      icon: MapIcon,
      title: t('memories', 'Map'),
    },
    {
      name: 'tags',
      icon: TagsIcon,
      title: t('memories', 'Tags'),
      if: config.systemtags_enabled,
    },
  ];
}

/** Navigation items to render, with hidden and unavailable entries removed. */
export function getNavItems(config: IConfig): NavItem[] {
  return navDefinition(config).filter(
    (item) => !NAV_HIDDEN.includes(item.name) && (item.if === undefined || Boolean(item.if)),
  );
}
