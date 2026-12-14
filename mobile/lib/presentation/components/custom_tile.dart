import 'package:flutter/cupertino.dart';

class CustomTile extends StatelessWidget {
  final IconData? icon;
  final String? title;
  final String? subtitle;
  final Widget? actionBtn;
  final VoidCallback? onTap;
  final Color? color;

  const CustomTile({
    super.key,
    this.icon,
    this.title,
    this.subtitle,
    this.actionBtn,
    this.onTap,
    this.color,
  });

  @override
  Widget build(BuildContext context) {
    final theme = CupertinoTheme.of(context);

    return GestureDetector(
      onTap: onTap,
      behavior: HitTestBehavior.opaque,
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 14),
        decoration: BoxDecoration(
          border: Border(
            bottom: BorderSide(
              color: color ??
                  CupertinoColors.separator.resolveFrom(context),
              width: 1,
            ),
          ),
        ),
        child: Row(
          children: [
            if (icon != null) ...[
              Icon(
                icon,
                size: 22,
                color: theme.primaryColor,
              ),
              const SizedBox(width: 12),
            ],
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (title != null)
                    Text(
                      title!,
                      style: theme.textTheme.textStyle.copyWith(
                        fontSize: 15,
                        fontWeight: FontWeight.w500,
                      ),
                    ),
                  if (subtitle != null) ...[
                    const SizedBox(height: 4),
                    Text(
                      subtitle!,
                      style: TextStyle(
                        fontSize: 12,
                        color: CupertinoColors.secondaryLabel
                            .resolveFrom(context),
                      ),
                    ),
                  ],
                ],
              ),
            ),
            if (actionBtn != null) ...[
              const SizedBox(width: 12),
              actionBtn!,
            ],
          ],
        ),
      ),
    );
  }
}