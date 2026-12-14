import {
  isRoutesDropIn,
  describeQuadlet,
  dropInPresets,
  dropInPresetsFor,
  dropInQuadlet,
  dropInTemplate,
  isLocalDropIn,
  isLpodDropIn,
  isHostPath,
  isQuadletFile,
  isSystemPath,
  isUnlabelledBind,
  lacksSelinuxLabel,
  quadletDocsUrl,
  localDropInName,
  renderQuadlet,
  restoreOwnerCommand,
  secretsIn,
  selinuxLabelCommands,
  selectedByDefault,
  withTheirQuadlets,
  splitQuadlets,
  takesDropIns,
  takesSelinuxLabel,
  volumeOptions,
} from '@/utils/quadlet'
import type { QuadletTypeOption } from '@/types'
import { expect, test } from 'vite-plus/test'

/**
 * The shared quadletTypes prop, as QuadletType::options() gives it.
 */
const quadletTypes: QuadletTypeOption[] = (
  ['container', 'pod', 'volume', 'network', 'kube', 'image', 'build'] as const
).map((value) => ({ label: value, value, section: value.charAt(0).toUpperCase() + value.slice(1) }))

test('writes sections and skips empty values and sections', () => {
  expect(
    renderQuadlet(
      {
        Container: [
          ['Image', 'docker.io/louislam/uptime-kuma:2'],
          ['Pod', ''],
          ['ReadOnly', true],
          ['AutoUpdate', null],
          ['PublishPort', '3001:3001/tcp'],
        ],
        Service: [['Restart', false]],
        Install: [['WantedBy', 'default.target']],
      },
      'uptime-kuma.container',
    ),
  ).toBe(
    '# uptime-kuma.container\n[Container]\nImage=docker.io/louislam/uptime-kuma:2\nReadOnly=true\nPublishPort=3001:3001/tcp\n\n[Install]\nWantedBy=default.target\n',
  )
})

test('gives the names of the referenced secrets', () => {
  expect(secretsIn('[Container]\nSecret=db-password,type=env,target=DB\nSecret=smtp\n# Secret=commented\n')).toEqual([
    'db-password',
    'smtp',
  ])
})

test('only accepts quadlet extensions', () => {
  expect(isQuadletFile('nextcloud.pod', quadletTypes)).toBe(true)
  expect(isQuadletFile('README.md', quadletTypes)).toBe(false)
  expect(isQuadletFile('pods.yml', quadletTypes)).toBe(false)
  expect(isQuadletFile('nextcloud-app.container.d/memory.conf', quadletTypes)).toBe(true)
  expect(isQuadletFile('nextcloud-app.container.d/memory.local.conf', quadletTypes)).toBe(false)
  expect(isQuadletFile('nextcloud-app.container.d/lpod-secret-db.conf', quadletTypes)).toBe(false)
  expect(isQuadletFile('nextcloud.env.d/memory.conf', quadletTypes)).toBe(false)
})

test('only ticks the yaml and env files that a unit refers to', () => {
  expect(
    selectedByDefault(
      [
        { name: 'app.kube', content: '[Kube]\nYaml=app.yaml\n' },
        { name: 'app.yaml', content: 'kind: Pod\n' },
        { name: 'web.container', content: '[Container]\nEnvironmentFile=web.env\n' },
        { name: 'web.env', content: 'A=1\n' },
        { name: 'pnpm-lock.yaml', content: 'lockfileVersion: 9\n' },
        { name: 'other.env', content: 'B=2\n' },
        { name: 'pods.yml', content: 'version: 1\n' },
        { name: 'README.md', content: '# App\n' },
      ],
      quadletTypes,
    ),
  ).toEqual(['app.kube', 'app.yaml', 'web.container', 'web.env'])
})

test('ticks the drop-ins of a repository with their Quadlets', () => {
  expect(
    selectedByDefault(
      [
        { name: 'web.container', content: '[Container]\n' },
        { name: 'web.container.d/memory.conf', content: '[Container]\nMemory=1G\n' },
      ],
      quadletTypes,
    ),
  ).toEqual(['web.container', 'web.container.d/memory.conf'])
})

test('installs a drop-in only with its Quadlet', () => {
  const dropIn = { name: 'web.container.d/memory.conf', content: '[Container]\nMemory=1G\n' }
  const unit = { name: 'web.container', content: '[Container]\n' }

  expect(withTheirQuadlets([unit, dropIn])).toEqual([unit, dropIn])
  expect(withTheirQuadlets([dropIn])).toEqual([])
})

test('names the image of a container and the ports of a pod', () => {
  expect(describeQuadlet({ name: 'app.container', content: 'Image=nextcloud:31\n' })).toBe('nextcloud:31')
  expect(describeQuadlet({ name: 'app.pod', content: 'PublishPort=8443:443\n' })).toBe('pod · ports 8443:443')
  expect(describeQuadlet({ name: 'app.container.d/memory.conf', content: 'Memory=1G\n' })).toBe(
    'drop-in for app.container',
  )
})

test('splits a .quadlets file into its units', () => {
  const content = [
    '---',
    '# FileName=web',
    '[Unit]',
    'Description=Web',
    '',
    '[Container]',
    'Image=nginx:1',
    'Volume=web-data.volume:/data',
    '  ---  ',
    '#FileName=web-data',
    '[Volume]',
    '---',
    '',
  ].join('\n')

  expect(
    splitQuadlets(
      [
        { name: 'web.quadlets', content },
        { name: 'web.env', content: 'A=1\n' },
      ],
      quadletTypes,
    ),
  ).toEqual({
    files: [
      {
        name: 'web.container',
        content:
          '# FileName=web\n[Unit]\nDescription=Web\n\n[Container]\nImage=nginx:1\nVolume=web-data.volume:/data\n',
      },
      { name: 'web-data.volume', content: '#FileName=web-data\n[Volume]\n' },
      { name: 'web.env', content: 'A=1\n' },
    ],
    errors: [],
  })
})

test('skips the sections of a .quadlets file that podman would refuse', () => {
  const content = [
    '[Container]\nImage=nginx:1',
    '# FileName=data\n[Service]\nType=oneshot',
    '# FileName=../data\n[Volume]',
    '# FileName=cache\n[Artifact]\nArtifact=quay.io/a/b:1',
    '# FileName=web\n[Network]',
    '# FileName=ok\n[Network]',
  ].join('\n---\n')

  expect(
    splitQuadlets(
      [
        { name: 'web.network', content: '[Network]\n' },
        { name: 'app.quadlets', content },
      ],
      quadletTypes,
    ),
  ).toEqual({
    files: [
      { name: 'web.network', content: '[Network]\n' },
      { name: 'ok.network', content: '# FileName=ok\n[Network]\n' },
    ],
    errors: [
      'app.quadlets, section 1: missing a "# FileName=NAME" comment.',
      'app.quadlets, section 2: no [Container], [Pod], [Volume], [Network], [Kube], [Image] or [Build] section.',
      'app.quadlets, section 3: "../data" isn\'t a valid file name.',
      "app.quadlets, section 4: Pods doesn't install .artifact units yet.",
      'app.quadlets, section 5: web.network is already in the list.',
    ],
  })
  expect(splitQuadlets([{ name: 'empty.quadlets', content: '---\n\n---\n' }], quadletTypes).errors).toEqual([
    'empty.quadlets: has no Quadlet sections.',
  ])
})

test("tells drop-ins from Quadlets, and lpod's own and local ones from the rest", () => {
  expect(dropInQuadlet('hello.container.d/memory.conf')).toBe('hello.container')
  expect(dropInQuadlet('hello.container')).toBeNull()
  expect(isLpodDropIn('hello.container.d/lpod-ondemand.conf')).toBe(true)
  expect(isLpodDropIn('hello.container.d/memory.conf')).toBe(false)
  expect(isLocalDropIn('hello.container.d/memory.local.conf')).toBe(true)
  expect(isLocalDropIn('hello.container.d/memory.conf')).toBe(false)
  expect(takesDropIns('hello.pod', quadletTypes)).toBe(true)
  expect(takesDropIns('hello.env', quadletTypes)).toBe(false)
})

test('names a new drop-in as a local one, and starts it with the section of its Quadlet', () => {
  expect(localDropInName('hello.container', 'memory')).toBe('hello.container.d/memory.local.conf')
  expect(localDropInName('hello.container', 'memory.local.conf')).toBe('hello.container.d/memory.local.conf')
  expect(dropInTemplate('hello.pod', quadletTypes)).toBe('[Pod]\n')
})

test('offers only the presets that fit a Quadlet, and starts a drop-in with the chosen one', () => {
  expect(dropInPresetsFor('hello.container', quadletTypes).map((preset) => preset.value)).toEqual([
    'logging',
    'resources',
    'lifecycle',
    'volumes',
    'hardening',
    'host-network',
    'start-at-boot',
    'manual-start',
    'sleep',
  ])
  expect(dropInPresetsFor('hello.pod', quadletTypes).map((preset) => preset.value)).toEqual([
    'lifecycle',
    'start-at-boot',
    'manual-start',
    'sleep',
  ])
  expect(dropInPresetsFor('hello.volume', quadletTypes)).toEqual([])

  expect(dropInTemplate('hello.container', quadletTypes, 'resources')).toContain('MemoryMax=1G')
  expect(dropInTemplate('hello.container', quadletTypes, 'logging')).toContain('LogLevelMax=info')
  expect(dropInTemplate('hello.volume', quadletTypes, 'resources')).toBe('[Volume]\n')
})

test("resets a container's volumes and copies its own Volume= lines to change", () => {
  const source = ['[Container]', 'Image=docker.io/library/hello:1', 'Volume=', 'Volume=hello-data:/data', ''].join('\n')

  const template = dropInTemplate('hello.container', quadletTypes, 'volumes', source)

  expect(template.startsWith('[Container]\n')).toBe(true)
  expect(template.endsWith('Volume=\nVolume=hello-data:/data\n')).toBe(true)
  expect(dropInTemplate('hello.container', quadletTypes, 'volumes').endsWith('Volume=\n')).toBe(true)
})

test("counts the drop-ins Pods writes for the proxy's routes as managed, and tells them from lpod's", () => {
  expect(isLpodDropIn('pods-proxy.container.d/pods-routes-hello.conf')).toBe(true)
  expect(isRoutesDropIn('pods-proxy.container.d/pods-routes-hello.conf')).toBe(true)
  expect(isRoutesDropIn('hello.container.d/lpod-ondemand.conf')).toBe(false)
  expect(isLpodDropIn('pods-proxy.container.d/pods-sablier.conf')).toBe(true)
  expect(isRoutesDropIn('pods-proxy.container.d/pods-sablier.conf')).toBe(true)
})

test('turns start at boot on or off in one drop-in, the off one with an empty WantedBy=', () => {
  expect(dropInTemplate('hello.container', quadletTypes, 'start-at-boot')).toContain('\nWantedBy=default.target\n')
  expect(dropInTemplate('hello.pod', quadletTypes, 'manual-start').endsWith('\nWantedBy=\n')).toBe(true)
  expect(
    dropInPresets
      .filter((preset) => ['start-at-boot', 'manual-start'].includes(preset.value))
      .map((preset) => preset.name ?? preset.value),
  ).toEqual(['start', 'start'])
})

test("joins the host network in place of the Quadlet's networks, which it resets first", () => {
  expect(dropInTemplate('hello.container', quadletTypes, 'host-network').endsWith('\nNetwork=\nNetwork=host\n')).toBe(
    true,
  )
  expect(dropInTemplate('hello.container', quadletTypes, 'hardening')).toContain('\nNoNewPrivileges=true\n')
})

test("links to Podman's page on a Quadlet's keys, for the host's Podman release", () => {
  expect(quadletDocsUrl('hello.container', quadletTypes, '6.2.1')).toBe(
    'https://docs.podman.io/en/v6.2.1/markdown/podman-container.unit.5.html',
  )
  expect(quadletDocsUrl('hello.pod.d/start.local.conf', quadletTypes, '6.2.1')).toBe(
    'https://docs.podman.io/en/v6.2.1/markdown/podman-pod.unit.5.html',
  )
  expect(quadletDocsUrl('hello.kube', quadletTypes, '6.3.0-dev')).toBe(
    'https://docs.podman.io/en/latest/markdown/podman-kube.unit.5.html',
  )
  expect(quadletDocsUrl('hello.volume', quadletTypes, null)).toBe(
    'https://docs.podman.io/en/latest/markdown/podman-volume.unit.5.html',
  )
  expect(quadletDocsUrl('hello.env', quadletTypes, '6.2.1')).toBeNull()
})

test('tells host paths from volumes in a Volume= source', () => {
  expect(isHostPath('/var/mnt/photos')).toBe(true)
  expect(isHostPath('%h/Media')).toBe(true)
  expect(isHostPath('./data')).toBe(true)
  expect(isHostPath('uptime-kuma-data')).toBe(false)
  expect(isHostPath('jellyfin-media.volume')).toBe(false)
})

test('never labels system folders, the home folder itself or anything under /etc and /run', () => {
  expect(
    ['/', '/etc/localtime', '/usr/share/zoneinfo', '%h', '%h/', '/home/blue', '/var', '/run/user/1000'].filter(
      isSystemPath,
    ),
  ).toHaveLength(8)
  expect(['%t/podman/podman.sock', '/var/mnt'].every(isSystemPath)).toBe(true)
  expect(['%h/Media', '/home/blue/Media', '/var/mnt/photos', '/srv/backups'].some(isSystemPath)).toBe(false)
  expect(takesSelinuxLabel('%h/Media')).toBe(true)
  expect(takesSelinuxLabel('/etc/localtime')).toBe(false)
  expect(takesSelinuxLabel('uptime-kuma-data')).toBe(false)
})

test('writes the label of a host folder after ro, and leaves it out where it never applies', () => {
  expect(volumeOptions('%h/Media', 'rw', 'Z')).toBe('Z')
  expect(volumeOptions('%h/Media', 'ro', 'z')).toBe('ro,z')
  expect(volumeOptions('%h/Media', 'rw', 'none')).toBe('')
  expect(volumeOptions('/etc/localtime', 'ro', 'Z')).toBe('ro')
  expect(volumeOptions('uptime-kuma-data', 'rw', 'Z')).toBe('')
})

test('points out a host folder a Volume= line mounts without an SELinux label', () => {
  expect(lacksSelinuxLabel('%h/uptime-kuma:/app/data')).toBe(true)
  expect(lacksSelinuxLabel('/var/mnt/photos:/photos:ro')).toBe(true)
  expect(lacksSelinuxLabel('%h/uptime-kuma:/app/data:Z')).toBe(false)
  expect(lacksSelinuxLabel('%h/Media:/media:ro,z,U')).toBe(false)
  expect(lacksSelinuxLabel('/etc/localtime:/etc/localtime:ro')).toBe(false)
  expect(lacksSelinuxLabel('jellyfin-media.volume:/media:rw')).toBe(false)

  const access = { file: 'uptime-kuma.container', kind: 'bind', key: 'Volume', value: '%h/uptime-kuma:/app/data' }

  expect(isUnlabelledBind(access)).toBe(true)
  expect(isUnlabelledBind({ ...access, key: 'Device', value: '%h/uptime-kuma' })).toBe(false)
  expect(isUnlabelledBind({ ...access, kind: 'device', key: 'AddDevice', value: '/dev/dri' })).toBe(false)
})

test('writes U after the label, but never on a system folder', () => {
  expect(volumeOptions('%h/Media', 'ro', 'z', 'U')).toBe('ro,z,U')
  expect(volumeOptions('uptime-kuma-data', 'rw', 'Z', 'U')).toBe('U')
  expect(volumeOptions('%h/Media', 'rw', 'Z', 'keep')).toBe('Z')
  expect(volumeOptions('/etc/localtime', 'ro', 'Z', 'U')).toBe('ro')
})

test('writes the commands that label a host folder or give it back, with %h as $HOME', () => {
  const commands = selinuxLabelCommands('%h/Media')

  expect(commands).toContain('sudo semanage fcontext -a -t container_file_t "$HOME/Media(/.*)?"\n')
  expect(commands).toContain('sudo restorecon -Rv "$HOME/Media"\n')
  expect(commands).toContain('chcon -Rt container_file_t "$HOME/Media"\n')
  expect(selinuxLabelCommands('/var/mnt/photos')).toContain('restorecon -Rv "/var/mnt/photos"')
  expect(restoreOwnerCommand('%h/Media')).toBe('podman unshare chown -R 0:0 "$HOME/Media"')
})

test('opts a container in to Sablier, with the exit code of a stop by SIGTERM counted as clean', () => {
  const template = dropInTemplate('hello.container', quadletTypes, 'sleep')

  expect(template.startsWith('[X-Sablier]\n')).toBe(true)
  expect(template).toContain('\nEnable=true\n')
  expect(template).toMatch(/\[Service\][\s\S]*\nSuccessExitStatus=143\n$/)
})
