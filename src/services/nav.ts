import { markRaw, type Component, type DeepReadonly } from 'vue';

import { translate as t } from '@services/l10n';

import ImageMultiple from 'vue-material-design-icons/ImageMultiple.vue';
import VideoIcon from 'vue-material-design-icons/PlayCircle.vue';
import FolderIcon from 'vue-material-design-icons/Folder.vue';
import DocumentIcon from 'vue-material-design-icons/FileDocumentMultipleOutline.vue';
import FamilyTreeIcon from 'vue-material-design-icons/FamilyTree.vue';
import Star from 'vue-material-design-icons/Star.vue';
import AlbumIcon from 'vue-material-design-icons/ImageAlbum.vue';
import ArchiveIcon from 'vue-material-design-icons/PackageDown.vue';
import TrashIcon from 'vue-material-design-icons/Delete.vue';
import DownloadIcon from 'vue-material-design-icons/TrayArrowDown.vue';
import CalendarIcon from 'vue-material-design-icons/Calendar.vue';
import PeopleIcon from 'vue-material-design-icons/AccountBoxMultiple.vue';
import MarkerIcon from 'vue-material-design-icons/MapMarker.vue';
import TagsIcon from 'vue-material-design-icons/Tag.vue';
import MapIcon from 'vue-material-design-icons/Map.vue';
import SearchIcon from 'vue-material-design-icons/Magnify.vue';

import type { IConfig as IConfigMutable } from '@typings';

type IConfig = DeepReadonly<IConfigMutable>;

export type NavItem = {
  /** Name of the route this item links to (see services/router.ts) */
  name: string;
  /** Human readable (translated) label */
  title: string;
  /** Icon component rendered through <component :is> */
  icon: Component;
  /** Item is only shown if this is truthy (always shown when undefined) */
  if?: unknown;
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
      icon: markRaw(ImageMultiple),
      title: t('memories', 'Timeline'),
    },
    {
      name: 'videos',
      icon: markRaw(VideoIcon),
      title: t('memories', 'Videos'),
    },
    {
      name: 'documents',
      icon: markRaw(DocumentIcon),
      title: t('memories', 'Documents'),
    },
    {
      name: 'genealogy',
      icon: markRaw(FamilyTreeIcon),
      title: t('memories', 'Family tree'),
      if: config.genealogy_enabled,
    },
    {
      name: 'explore',
      icon: markRaw(SearchIcon),
      title: t('memories', 'Explore'),
    },
    {
      name: 'folders',
      icon: markRaw(FolderIcon),
      title: t('memories', 'Folders'),
    },
    {
      name: 'favorites',
      icon: markRaw(Star),
      title: t('memories', 'Favorites'),
    },
    {
      name: 'albums-list',
      icon: markRaw(AlbumIcon),
      title: t('memories', 'Albums'),
      if: config.albums_enabled,
    },
    {
      name: 'recognize-list',
      icon: markRaw(PeopleIcon),
      title: recognize || '',
      if: recognize,
    },
    {
      name: 'facerecognition-list',
      icon: markRaw(PeopleIcon),
      title: facerecognition || '',
      if: facerecognition,
    },
    {
      name: 'xmpfaces-list',
      icon: markRaw(PeopleIcon),
      title: xmpfaces || '',
      if: xmpfaces,
    },
    {
      name: 'archive',
      icon: markRaw(ArchiveIcon),
      title: t('memories', 'Archive'),
    },
    {
      name: 'thisday',
      icon: markRaw(CalendarIcon),
      title: t('memories', 'On this day'),
    },
    {
      name: 'places-list',
      icon: markRaw(MarkerIcon),
      title: t('memories', 'Places'),
      if: config.places_gis > 0,
    },
    {
      name: 'map',
      icon: markRaw(MapIcon),
      title: t('memories', 'Map'),
    },
    {
      name: 'tags-list',
      icon: markRaw(TagsIcon),
      title: t('memories', 'Tags'),
      if: config.systemtags_enabled,
    },
    {
      name: 'downloads',
      icon: markRaw(DownloadIcon),
      title: t('memories', 'Downloads'),
    },
    {
      name: 'trash',
      icon: markRaw(TrashIcon),
      title: t('memories', 'Trash'),
    },
  ];
}

/** Navigation items to render, with hidden and unavailable entries removed. */
export function getNavItems(config: IConfig): NavItem[] {
  return navDefinition(config).filter(
    (item) => !NAV_HIDDEN.includes(item.name) && (item.if === undefined || Boolean(item.if)),
  );
}
