const protectedCategories: Record<string, string> = {
  apps: 'Applications',
  volumes: 'Volumes',
  images: 'Images',
  containers: 'Containers',
  networks: 'Networks',
  secrets: 'Secrets',
  files: "Applications' files",
}

/**
 * What a category of lpod.conf's protect keeps lpod from removing, such as "Volumes".
 */
export function protectedLabel(category: string): string {
  return protectedCategories[category] ?? category
}
