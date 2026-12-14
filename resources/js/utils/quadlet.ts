import type { QuadletHostAccessData, QuadletTypeOption, SelinuxLabel, VolumeMode, VolumeOwnership } from '@/types'
import hardening from '@/drop-ins/hardening.conf?raw'
import hostNetwork from '@/drop-ins/host-network.conf?raw'
import lifecycle from '@/drop-ins/lifecycle.conf?raw'
import logging from '@/drop-ins/logging.conf?raw'
import manualStart from '@/drop-ins/manual-start.conf?raw'
import resources from '@/drop-ins/resources.conf?raw'
import sleep from '@/drop-ins/sleep.conf?raw'
import startAtBoot from '@/drop-ins/start-at-boot.conf?raw'
import volumes from '@/drop-ins/volumes.conf?raw'

export type QuadletEntry = [key: string, value: string | number | boolean | null | undefined]

export type QuadletSections = Record<string, QuadletEntry[]>

export type QuadletFile = { name: string; content: string }

/**
 * Writes the sections as a Quadlet unit file, skipping empty values and empty sections.
 */
export function renderQuadlet(sections: QuadletSections, header?: string): string {
  const blocks = Object.entries(sections)
    .map(([section, entries]) => {
      const lines = entries
        .filter(([, value]) => value !== null && value !== undefined && value !== '' && value !== false)
        .map(([key, value]) => `${key}=${value === true ? 'true' : value}`)

      return lines.length ? `[${section}]\n${lines.join('\n')}` : null
    })
    .filter(Boolean)

  return `${header ? `# ${header}\n` : ''}${blocks.join('\n\n')}\n`
}

/**
 * The secret names a Quadlet file references with Secret=.
 */
export function secretsIn(content: string): string[] {
  return [...content.matchAll(/^Secret=([^,\s]+)/gm)].map((match) => match[1] as string)
}

/**
 * The first value of a key, e.g. the Image= of a container.
 */
export function valueOf(content: string, key: string): string | null {
  return new RegExp(`^${key}=(.+)$`, 'm').exec(content)?.[1]?.trim() ?? null
}

/**
 * The repository manifest Pods reads when fetching from Git. It's never installed.
 */
export const manifestFile = 'pods.yml'

/**
 * Files that units use, rather than units themselves: Kubernetes YAML for a .kube unit and
 * environment files. A repository root has plenty of unrelated ones, such as pnpm-lock.yaml.
 */
const supportExtensions = ['env', 'yaml', 'yml']

const extensionOf = (name: string): string => name.split('.').pop() ?? ''

/**
 * A file Pods installs: a Quadlet of one of the types, a file units use, or a repository's drop-in.
 */
export function isQuadletFile(name: string, types: QuadletTypeOption[]): boolean {
  return (
    name !== manifestFile &&
    (typeOf(name, types) !== undefined ||
      supportExtensions.includes(extensionOf(name)) ||
      isRepositoryDropIn(name, types))
  )
}

/**
 * A drop-in a repository ships next to one of its Quadlets (hello.container.d/memory.conf), which Pods
 * installs with it: not lpod's own, the proxy routes' or a local one, which belongs to the host.
 */
export function isRepositoryDropIn(name: string, types: QuadletTypeOption[]): boolean {
  const quadlet = dropInQuadlet(name)

  return quadlet !== null && typeOf(quadlet, types) !== undefined && !isLpodDropIn(name) && !isLocalDropIn(name)
}

/**
 * The files to install from the ones ticked: a drop-in only goes along with its Quadlet, since it's
 * written next to the installed Quadlet.
 */
export function withTheirQuadlets(files: QuadletFile[]): QuadletFile[] {
  const names = files.map((file) => file.name)

  return files.filter((file) => {
    const quadlet = dropInQuadlet(file.name)

    return quadlet === null || names.includes(quadlet)
  })
}

/**
 * The files to tick when they're fetched or uploaded: every unit and its drop-ins, and a YAML or
 * .env file only when one of those units refers to it by name.
 */
export function selectedByDefault(files: QuadletFile[], types: QuadletTypeOption[]): string[] {
  const units = files.filter((file) => typeOf(file.name, types) !== undefined)

  return files
    .filter((file) => isQuadletFile(file.name, types))
    .filter(
      (file) =>
        !supportExtensions.includes(extensionOf(file.name)) || units.some((unit) => unit.content.includes(file.name)),
    )
    .map((file) => file.name)
}

/**
 * What a Quadlet file defines, for the file list of the install page.
 */
export function describeQuadlet(file: QuadletFile): string {
  const quadlet = dropInQuadlet(file.name)

  if (quadlet !== null) {
    return `drop-in for ${quadlet}`
  }

  const kind = file.name.split('.').pop()

  if (kind === 'container') {
    return valueOf(file.content, 'Image') ?? 'container'
  }

  if (kind === 'pod') {
    const ports = [...file.content.matchAll(/^PublishPort=(.+)$/gm)].map((match) => match[1])

    return ports.length ? `pod · ports ${ports.join(', ')}` : 'pod'
  }

  return kind ?? 'file'
}

const multiQuadletName = /^[A-Za-z0-9][A-Za-z0-9_.@-]{0,127}$/

export type SplitQuadlets = { files: QuadletFile[]; errors: string[] }

/**
 * Splits each .quadlets file (Podman 5.8+) into its units, following Podman's parseMultiQuadletFile:
 * sections are separated by a line holding only ---, each needs a "# FileName=NAME" comment, and the
 * first recognised [Section] header decides the extension: one of the types (the shared quadletTypes),
 * or [Artifact], which Pods doesn't install. Other files pass through unchanged.
 */
export function splitQuadlets(files: QuadletFile[], types: QuadletTypeOption[]): SplitQuadlets {
  const kinds: string[] = [...types.map((type) => type.value), 'artifact']

  const result: SplitQuadlets = { files: [], errors: [] }

  const add = (file: QuadletFile, origin: string): void => {
    if (result.files.some((existing) => existing.name === file.name)) {
      result.errors.push(`${origin}: ${file.name} is already in the list.`)

      return
    }

    result.files.push(file)
  }

  for (const file of files) {
    if (extensionOf(file.name) !== 'quadlets') {
      add(file, file.name)

      continue
    }

    const sections = file.content
      .split('\n')
      .reduce<string[][]>(
        (sections, line) => {
          if (line.trim() === '---') {
            sections.push([])
          } else {
            sections[sections.length - 1]?.push(line)
          }

          return sections
        },
        [[]],
      )
      .map((lines) => lines.join('\n').trim())

    if (sections.every((content) => content === '')) {
      result.errors.push(`${file.name}: has no Quadlet sections.`)

      continue
    }

    sections.forEach((content, index) => {
      if (content === '') {
        return
      }

      const origin = `${file.name}, section ${index + 1}`
      const lines = content.split('\n').map((line) => line.trim())

      const kind = lines
        .filter((line) => line.startsWith('[') && line.endsWith(']'))
        .map((line) => line.slice(1, -1).toLowerCase())
        .find((section) => kinds.includes(section))

      const name = lines
        .filter((line) => line.startsWith('#'))
        .map((line) => line.slice(1).trim())
        .find((comment) => comment.startsWith('FileName='))
        ?.slice('FileName='.length)
        .trim()

      if (!kind) {
        result.errors.push(`${origin}: no [Container], [Pod], [Volume], [Network], [Kube], [Image] or [Build] section.`)
      } else if (kind === 'artifact') {
        result.errors.push(`${origin}: Pods doesn't install .artifact units yet.`)
      } else if (!name) {
        result.errors.push(`${origin}: missing a "# FileName=NAME" comment.`)
      } else if (!multiQuadletName.test(name)) {
        result.errors.push(`${origin}: "${name}" isn't a valid file name.`)
      } else {
        add({ name: `${name}.${kind}`, content: `${content}\n` }, origin)
      }
    })
  }

  return result
}

/**
 * The Quadlet a drop-in belongs to, as lpod names it (hello.container.d/memory.conf), or null for any other file.
 */
export function dropInQuadlet(name: string): string | null {
  return /^([^/]+\.([a-z]+))\.d\/[^/]+\.conf$/.exec(name)?.[1] ?? null
}

/**
 * Drop-ins lpod writes itself (lpod-ondemand.conf), and the ones Pods writes for the proxy's routes
 * (pods-routes-hello.conf, pods-sablier.conf), which only their own settings change.
 */
export function isLpodDropIn(name: string): boolean {
  return /\.d\/((lpod|pods-routes)-[^/]+|pods-sablier)\.conf$/.test(name)
}

/**
 * The proxy's drop-ins for the networks of its routes: an application's (pods-proxy.container.d/pods-routes-hello.conf),
 * and Sablier's, which sleeping applications share (pods-sablier.conf).
 */
export function isRoutesDropIn(name: string): boolean {
  return /\.d\/(pods-routes-[^/]+|pods-sablier)\.conf$/.test(name)
}

/**
 * Drop-ins that belong to the host (memory.local.conf): Pods never tracks them, and updates leave them alone.
 */
export function isLocalDropIn(name: string): boolean {
  return /\.d\/[^/]+\.local\.conf$/.test(name)
}

/**
 * Whether a Quadlet takes drop-ins, so one can be added for it: every one of the types does.
 */
export function takesDropIns(name: string, types: QuadletTypeOption[]): boolean {
  return typeOf(name, types) !== undefined && !name.includes('/')
}

/**
 * The name of a local drop-in for a Quadlet: hello.container and memory give hello.container.d/memory.local.conf.
 */
export function localDropInName(quadlet: string, name: string): string {
  return `${quadlet}.d/${name.replace(/(\.local)?\.conf$/, '')}.local.conf`
}

export type DropInPreset = {
  value: string
  label: string
  description: string
  /** The Quadlet types it fits, by extension. */
  types: string[]
  content: string
  /** A key whose lines the drop-in copies from the Quadlet, after its own content, so they can be changed. */
  copies?: string
  /** The drop-in's default name, when it isn't the value: presets that undo each other share one, to replace it. */
  name?: string
}

/**
 * Starting points for a new drop-in, beyond the section of its Quadlet's type. The content of each is in
 * resources/js/drop-ins.
 */
export const dropInPresets: DropInPreset[] = [
  {
    value: 'logging',
    label: 'Logging',
    description: 'Limit what the journal keeps of this unit',
    types: ['container'],
    content: logging,
  },
  {
    value: 'resources',
    label: 'Resources',
    description: 'Cap memory, CPU and processes',
    types: ['container', 'kube'],
    content: resources,
  },
  {
    value: 'lifecycle',
    label: 'Lifecycle',
    description: 'Restart policy, timeouts and start limits',
    types: ['container', 'pod', 'kube'],
    content: lifecycle,
  },
  {
    value: 'volumes',
    label: 'Volumes',
    description: "Replace the Quadlet's volumes",
    types: ['container'],
    content: volumes,
    copies: 'Volume',
  },
  {
    value: 'hardening',
    label: 'Hardening',
    description: 'No new privileges, fewer capabilities, a read-only root',
    types: ['container'],
    content: hardening,
  },
  {
    value: 'host-network',
    label: 'Host network',
    description: "Use the host's network instead of a Podman network",
    types: ['container'],
    content: hostNetwork,
  },
  {
    value: 'start-at-boot',
    label: 'Start at boot',
    description: 'Start the unit when the host boots',
    types: ['container', 'pod', 'kube'],
    content: startAtBoot,
    name: 'start',
  },
  {
    value: 'manual-start',
    label: 'Manual start',
    description: 'Only start the unit by hand, not at boot',
    types: ['container', 'pod', 'kube'],
    content: manualStart,
    name: 'start',
  },
  {
    value: 'sleep',
    label: 'Sleep with Sablier',
    description: 'Stop the unit while idle, and start it on a visit',
    types: ['container', 'pod'],
    content: sleep,
  },
]

/**
 * The presets that fit a Quadlet's type.
 */
export function dropInPresetsFor(quadlet: string, types: QuadletTypeOption[]): DropInPreset[] {
  const type = typeOf(quadlet, types)?.value

  return type ? dropInPresets.filter((preset) => preset.types.includes(type)) : []
}

/**
 * What a new drop-in for a Quadlet starts with: a preset's content when it fits the Quadlet, or else the section of
 * its type. A preset that copies a key gets the Quadlet's own lines of it from its content (source).
 */
export function dropInTemplate(quadlet: string, types: QuadletTypeOption[], preset?: string, source = ''): string {
  const match = dropInPresetsFor(quadlet, types).find((option) => option.value === preset)

  if (match) {
    const copied = match.copies ? linesOf(source, match.copies) : []

    return match.content + copied.map((line) => `${line}\n`).join('')
  }

  const section = typeOf(quadlet, types)?.section

  return section ? `[${section}]\n` : ''
}

/**
 * Podman's page on a Quadlet's keys, for a Quadlet or one of its drop-ins, in the docs of the host's Podman release
 * (6.2.1), or the latest docs for a version that isn't a plain release. Null for any other file.
 */
export function quadletDocsUrl(name: string, types: QuadletTypeOption[], podman: string | null): string | null {
  const type = typeOf(dropInQuadlet(name) ?? name, types)?.value

  if (!type) {
    return null
  }

  const version = podman && /^\d+\.\d+\.\d+$/.test(podman) ? `v${podman}` : 'latest'

  return `https://docs.podman.io/en/${version}/markdown/podman-${type}.unit.5.html`
}

/**
 * The lines that set a key with a value (Volume=data:/data), leaving out empty ones that reset it.
 */
function linesOf(content: string, key: string): string[] {
  return content
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line.startsWith(`${key}=`) && line.length > key.length + 1)
}

/**
 * The type of a Quadlet file, by its extension, or undefined for any other file.
 */
function typeOf(name: string, types: QuadletTypeOption[]): QuadletTypeOption | undefined {
  const extension = name.split('.').pop() ?? ''

  return types.find((type) => type.value === extension)
}

/**
 * Whether a Volume= source is a path on the host rather than a volume: an absolute path, one relative to the unit
 * file, or one starting with a systemd specifier such as %h.
 */
export function isHostPath(source: string): boolean {
  return /^(\/|\.\.?\/|%)/.test(source.trim())
}

/**
 * Host paths that must never be relabelled, since other services on the host use them: the root, home and system
 * folders themselves, everything under /etc, /usr, /run and the like, and the runtime directory (%t).
 */
const systemPaths =
  /^(\/|%h|\/home(\/[^/]+)?|\/root|\/var|\/var\/mnt|\/srv|\/mnt|\/media|\/opt|\/tmp)\/?$|^(\/etc|\/usr|\/boot|\/proc|\/sys|\/dev|\/run|\/lib|\/lib64|\/bin|\/sbin|%t)(\/|$)/

export function isSystemPath(source: string): boolean {
  return systemPaths.test(source.trim())
}

/**
 * Whether Pods may add an SELinux label to a Volume= source: a host path that isn't a system one. A named volume
 * doesn't need one, since Podman labels its own storage.
 */
export function takesSelinuxLabel(source: string): boolean {
  return isHostPath(source) && !isSystemPath(source)
}

/**
 * The options of a Volume= line: ro, the SELinux label for a host folder that takes one, and U, such as ro,Z,U.
 * A system path never gets U, since it would change the owner of the host's own files.
 */
export function volumeOptions(
  source: string,
  mode: VolumeMode,
  label: SelinuxLabel,
  ownership: VolumeOwnership = 'keep',
): string {
  return [
    mode === 'ro' ? 'ro' : null,
    label !== 'none' && takesSelinuxLabel(source) ? label : null,
    ownership === 'U' && !isSystemPath(source) ? 'U' : null,
  ]
    .filter(Boolean)
    .join(',')
}

/**
 * A host path as a shell reads it: %h becomes $HOME, for commands to run on the host.
 */
function shellPath(source: string): string {
  return source.trim().replace(/^%h(?=\/|$)/, '$HOME')
}

/**
 * Commands that label a host folder for containers by hand, in place of z or Z: semanage records the label, so it
 * survives a relabel of the whole host, and restorecon applies it. Like z, it lets every container use the folder.
 */
export function selinuxLabelCommands(source: string): string {
  const path = shellPath(source)

  return [
    '# Label it once, so it survives a relabel of the host',
    `sudo semanage fcontext -a -t container_file_t "${path}(/.*)?"`,
    `sudo restorecon -Rv "${path}"`,
    '# Or for now only, until the next relabel',
    `chcon -Rt container_file_t "${path}"`,
    '# Check the label: container_file_t',
    `ls -Zd "${path}"`,
  ].join('\n')
}

/**
 * The command that gives a host folder back to the host user after U changed its owner: root in the user namespace
 * of a rootless host is the user.
 */
export function restoreOwnerCommand(source: string): string {
  return `podman unshare chown -R 0:0 "${shellPath(source)}"`
}

/**
 * Whether a Volume= value mounts a host folder without an SELinux label (z or Z), so a container can't read it on a
 * host with SELinux enforcing. A system path is left out, since it must never get one.
 */
export function lacksSelinuxLabel(value: string): boolean {
  const [source = '', , options = ''] = value.split(':')

  return takesSelinuxLabel(source) && !options.split(',').some((option) => option === 'z' || option === 'Z')
}

/**
 * Whether a line lpod quadlet check reports as reaching the host is a Volume= host folder without an SELinux label.
 */
export function isUnlabelledBind(access: QuadletHostAccessData): boolean {
  return access.kind === 'bind' && access.key === 'Volume' && lacksSelinuxLabel(access.value)
}

const hostAccessKinds: Record<string, string> = {
  bind: 'Host folder',
  command: 'Host command',
  podman_args: 'Podman arguments',
  kube: 'Kubernetes YAML',
  build: 'Build context',
  device: 'Host device',
}

/**
 * What a line lpod quadlet check reports as reaching the host is, such as "Host folder" for a bind mount.
 */
export function hostAccessLabel(kind: string): string {
  return hostAccessKinds[kind] ?? kind
}
