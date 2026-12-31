// As the server keeps it (config/attachments.php): a JPEG of at most 1600px,
// without where and with what it was taken. A phone's own photo may be larger
// than the server opens, and slow to send.
const longSide = 1600;
const quality = 0.8;

// Null when the browser cannot open it.
export async function shrinkPhoto(file: Blob): Promise<Blob | null> {
    let picture: ImageBitmap;
    try {
        picture = await createImageBitmap(file, {
            imageOrientation: 'from-image',
        });
    } catch {
        return null;
    }
    const scale = Math.min(
        1,
        longSide / Math.max(picture.width, picture.height),
    );
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(picture.width * scale));
    canvas.height = Math.max(1, Math.round(picture.height * scale));
    canvas
        .getContext('2d')
        ?.drawImage(picture, 0, 0, canvas.width, canvas.height);
    picture.close();
    return await new Promise((resolve) => {
        canvas.toBlob(resolve, 'image/jpeg', quality);
    });
}
